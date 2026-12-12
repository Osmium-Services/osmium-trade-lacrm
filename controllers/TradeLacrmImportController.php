<?php

declare(strict_types=1);

namespace Osmium\Services\TradeLacrm\Controllers;

use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Services\TradeLacrm\Models\TradeLacrmHooks;
use Osmium\Services\TradeLacrm\Models\TradeLacrmImport;

/**
 * Bulk import of trade customers from Less Annoying CRM, when it is the selected customer source.
 *
 * Routes:
 *   - index()  → /admin/trade/lacrm-import/         (the page)
 *   - action() → /admin/trade/lacrm-import/action/  (JSON: preview, run)
 */
class TradeLacrmImportController extends AdminController
{
    private const RECORD_TYPE = 'trade_customer';

    public function index(): void
    {
        $notAdmin = !$this->isAdmin();
        if ($notAdmin) $this->redirect('trade/customers/');

        $this->data['admin']['importAvailable'] = TradeLacrmHooks::importer($this->database()) !== null;
        $this->setView('trade-lacrm-import/index.phtml');
    }

    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        if (!$isPost) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $csrfValid = $this->admin->auth->validateCsrfJson($input);
        if (!$csrfValid) $this->admin->jsonError('Invalid request token. Please refresh and try again.');

        $notAdmin = !$this->isAdmin();
        if ($notAdmin) $this->admin->jsonError('Only an administrator can import customers');

        $importer = TradeLacrmHooks::importer($this->database());
        $noSource = $importer === null;
        if ($noSource) {
            $this->admin->jsonError('Less Annoying CRM is not the selected customer source.');

            return;
        }

        \set_time_limit(300); // LACRM is asked for each contact, a batch at a time

        // The response is sent outside the try: jsonSuccess() ends the request by throwing, and a catch here would turn that into an error
        try {
            $result = $this->run(importer: $importer, action: (string) ($input['action'] ?? ''));
        } catch (\Throwable $e) {
            $this->admin->jsonError($e->getMessage());
            return;
        }

        $this->admin->jsonSuccess($result);
    }

    /** @return array<string, mixed> */
    private function run(TradeLacrmImport $importer, string $action): array
    {
        $unavailable = 'Less Annoying CRM is not connected, or no Won status is set in its settings.';

        if ($action === 'preview') {
            $preview = $importer->preview();
            if ($preview === null) throw new \RuntimeException($unavailable);

            return ['success' => true] + $preview;
        }

        if ($action === 'lost_preview') {
            $preview = $importer->previewLost();
            if ($preview === null) throw new \RuntimeException($unavailable);

            return ['success' => true] + $preview;
        }

        if ($action === 'lost_run') return $this->suspendLost($importer, $unavailable);

        $isRun = $action === 'run';
        if (!$isRun) throw new \InvalidArgumentException('Unknown action');

        $result = $importer->run();
        if ($result === null) throw new \RuntimeException($unavailable);

        $this->admin->model->changelog->log(
            description: "Imported {$result['imported']} trade customers from Less Annoying CRM",
            recordType: self::RECORD_TYPE,
            recordId: 0,
        );

        return ['success' => true] + $result;
    }

    /** @return array<string, mixed> */
    private function suspendLost(TradeLacrmImport $importer, string $unavailable): array
    {
        $result = $importer->suspendLost();
        if ($result === null) throw new \RuntimeException($unavailable);

        $this->admin->model->changelog->log(
            description: "Suspended {$result['suspended']} trade customers whose sales are lost in Less Annoying CRM",
            recordType: self::RECORD_TYPE,
            recordId: 0,
        );

        return ['success' => true] + $result;
    }

    private function database(): OsmiumPDO
    {
        return $this->osmium->dataSource ?? throw new \LogicException('The service needs a database connection');
    }
}
