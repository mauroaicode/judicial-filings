<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $servicesPath = base_path('src/Application');

    // Check if any Services directories exist
    $hasServices = false;
    if (File::exists($servicesPath)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($servicesPath, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir() && $file->getFilename() === 'Services') {
                $hasServices = true;
                break;
            }
        }
    }

    if (! $hasServices) {
        test()->markTestSkipped('No Services directories found in Application layer.');
    }

    $this->arch()->ignore([
        'Src\Application\AppUser\Chat\Services\OpenAIThreadManager',
        'Src\Application\AppUser\Chat\Services\OpenAIAssistantRunner',
        'Src\Application\Admin\Process\Services\ProcessImportExcelReader', // reader with parse() for Excel radicado list
        'Src\Application\Admin\Process\Services\PrivateProcessExcelReader', // reader with parse() for private-process Excel rows
        'Src\Application\Admin\Process\Services\ProcessImportBatchService', // dispatch() is the public entry point for batch queuing
        'Src\Application\Admin\Process\Services\PrivateImportSubjectNamesSplitter', // static row helper for private Excel import
        'Src\Application\Admin\Process\Services\ActuacionImportRowIdentity', // row helper: keeps distinct Excel actuaciones with the same date/action
        'Src\Application\Admin\Process\Services\OrganizationProcessExportService', // queue/rerun/download/history entry points for export API
        'Src\Application\Admin\Process\Services\AdminProcessExportService', // queue/rerun/find/download entry points for admin export API
        'Src\Application\AppUser\Process\Services\AppUserProcessExportService', // queue/rerun/find/download entry points for app-user export API
        'Src\Application\Shared\EkoguiAudit\Services\EkoguiExcelReaderService', // read() entry point for Ekogui audit Excel reader
        'Src\Application\Shared\EkoguiAudit\Services\EkoguiAuditExcelBuilderService', // buildFromRun() entry point for Ekogui audit report builder
        'Src\Application\Shared\EkoguiAudit\Services\EkoguiSubjectComparatorService', // compare() entry point for Ekogui audit subject comparison
        'Src\Application\Shared\EkoguiAudit\Services\EkoguiRadicadoConsultService', // consult() entry point for Ekogui audit radicado lookup
    ]);
});

arch('ensure services in the Application layer use prefix "Service"')
    ->expect('Src\Application\*\*\Services')
    ->toBeClasses()
    ->toHaveSuffix('Service');

arch('ensure services have only \'handle\' or \'__construct\' as public methods')
    ->expect('Src\Application\*\*\Services')
    ->toBeClasses()
    ->toHaveSuffix('Service')
    ->not->toHavePublicMethodsBesides(['__construct', 'handle']);
