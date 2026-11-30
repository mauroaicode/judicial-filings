<?php

use Illuminate\Support\Facades\Route;
use Src\Application\AppUser\Organization\Controllers\GetOrganizationProcessQuotaController;
use Src\Application\AppUser\Process\Controllers\AppUserProcessExportController;
use Src\Application\AppUser\Process\Controllers\ManualRegistrationRequestController;
use Src\Application\AppUser\Process\Controllers\ProcessConfigController;
use Src\Application\AppUser\Process\Controllers\ProcessController;
use Src\Application\AppUser\Process\Controllers\ProcessImportHistoryController;
use Src\Application\AppUser\Process\Controllers\ProcessInstancesController;
use Src\Application\AppUser\Process\Controllers\TrashOrganizationProcessesController;
use Src\Application\Shared\Process\Timeline\Controllers\ProcessTimelineController;
use Src\Application\Shared\Task\Controllers\ProcessTaskController;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('process-quota', GetOrganizationProcessQuotaController::class);
    Route::get('processes', [ProcessController::class, 'index']);
    Route::post('processes', [ProcessController::class, 'store']);
    Route::delete('processes', [TrashOrganizationProcessesController::class, 'destroyMany']);

    // Specific named routes must come before wildcard {id} routes
    Route::post('processes/export', [AppUserProcessExportController::class, 'store'])
        ->name('processes.export');
    Route::get('processes/exports', [AppUserProcessExportController::class, 'index'])
        ->name('processes.exports.index');
    Route::get('processes/exports/{processExport}', [AppUserProcessExportController::class, 'show'])
        ->whereUuid('processExport')
        ->name('processes.exports.show');
    Route::post('processes/exports/{processExport}/rerun', [AppUserProcessExportController::class, 'rerun'])
        ->whereUuid('processExport')
        ->name('processes.exports.rerun');
    Route::get('processes/exports/{processExport}/download', [AppUserProcessExportController::class, 'download'])
        ->whereUuid('processExport')
        ->name('processes.exports.download');

    Route::get('processes/import-history', [ProcessImportHistoryController::class, 'index']);
    Route::get('processes/manual-registration-requests', [ManualRegistrationRequestController::class, 'index']);
    Route::post('processes/manual-registration-requests', [ManualRegistrationRequestController::class, 'store']);

    Route::get('processes/{id}', [ProcessController::class, 'show']);
    Route::get('processes/{id}/export-pdf', [ProcessController::class, 'exportPdf'])->whereUuid('id');
    Route::delete('processes/{id}', [TrashOrganizationProcessesController::class, 'destroy'])->whereUuid('id');
    Route::patch('processes/{id}/status', [ProcessController::class, 'toggleStatus']);
    Route::get('processes/{id}/instances', [ProcessInstancesController::class, 'index']);
    Route::get('processes/{processId}/tasks', [ProcessTaskController::class, 'index'])->whereUuid('processId');
    Route::get('processes/{processId}/timeline', [ProcessTimelineController::class, 'index'])->whereUuid('processId');

    // Configuration routes (Semaphore, Lawyer Role)
    Route::get('config/processes/roles', [ProcessConfigController::class, 'roles']);
    Route::post('processes/{id}/config/roles', [ProcessConfigController::class, 'update']);
    Route::patch('processes/bulk-config/roles', [ProcessConfigController::class, 'bulkUpdate']);
});
