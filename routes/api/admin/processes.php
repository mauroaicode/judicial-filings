<?php

use Illuminate\Support\Facades\Route;
use Src\Application\Admin\Process\Controllers\AdminManualRegistrationRequestController;
use Src\Application\Admin\Process\Controllers\AdminProcessActionController;
use Src\Application\Admin\Process\Controllers\AdminProcessActionDocumentController;
use Src\Application\Admin\Process\Controllers\AdminProcessConfigController;
use Src\Application\Admin\Process\Controllers\AdminProcessDetailController;
use Src\Application\Admin\Process\Controllers\AdminProcessExportController;
use Src\Application\Admin\Process\Controllers\AdminProcessExportHistoryController;
use Src\Application\Admin\Process\Controllers\AdminProcessImportHistoryController;
use Src\Application\Admin\Process\Controllers\AdminProcessInstancesController;
use Src\Application\Admin\Process\Controllers\AdminProcessOrganizationController;
use Src\Application\Admin\Process\Controllers\AdminProcessStatusController;
use Src\Application\Admin\Process\Controllers\AdminProcessSubjectController;
use Src\Application\Admin\Process\Controllers\AdminTrashOrganizationProcessesController;
use Src\Application\Admin\Process\Controllers\PrivateProcessExcelImportController;
use Src\Application\Admin\Process\Controllers\ProcessActuacionesImportController;
use Src\Application\Admin\Process\Controllers\ProcessController;
use Src\Application\Admin\Process\Controllers\ProcessImportController;

Route::middleware(['auth:sanctum', 'admin.role'])->group(function () {
    Route::get('config/processes/roles', [AdminProcessConfigController::class, 'roles']);
    Route::post('processes/{processId}/organizations/{organizationId}/config/roles', [AdminProcessConfigController::class, 'update'])
        ->whereUuid(['processId', 'organizationId']);
    Route::patch('processes/{processId}/organizations/{organizationId}/status', [AdminProcessStatusController::class, 'update'])
        ->whereUuid(['processId', 'organizationId']);
    Route::delete('processes', [AdminTrashOrganizationProcessesController::class, 'destroyMany']);
    Route::delete('processes/{id}', [AdminTrashOrganizationProcessesController::class, 'destroy'])->whereUuid('id');
    Route::put('processes/{processId}/subjects', [AdminProcessSubjectController::class, 'sync'])
        ->whereUuid('processId');
    Route::delete('processes/{processId}/subjects/{subjectId}', [AdminProcessSubjectController::class, 'destroy'])
        ->whereUuid(['processId', 'subjectId']);
    Route::post('processes/{processId}/organizations', [AdminProcessOrganizationController::class, 'store'])
        ->whereUuid('processId');
    Route::delete('processes/{processId}/organizations/{organizationId}', [AdminProcessOrganizationController::class, 'destroy'])
        ->whereUuid(['processId', 'organizationId']);

    Route::get('processes', [ProcessController::class, 'index']);
    Route::get('processes/{id}', [AdminProcessDetailController::class, 'show'])->whereUuid('id');
    Route::patch('processes/{id}', [AdminProcessDetailController::class, 'update'])->whereUuid('id');
    Route::get('processes/{id}/actions', [AdminProcessActionController::class, 'index'])->whereUuid('id');
    Route::patch('processes/{id}/actions/{actionId}', [AdminProcessActionController::class, 'update'])
        ->whereUuid(['id', 'actionId']);
    Route::post('processes/{id}/actions/{actionId}/mark-removed-from-judicial-branch', [AdminProcessActionController::class, 'markRemovedFromJudicialBranch'])
        ->whereUuid(['id', 'actionId']);
    Route::post('processes/{processId}/actions/{actionId}/documents', [AdminProcessActionDocumentController::class, 'store'])
        ->whereUuid(['processId', 'actionId']);
    Route::get('media/{mediaId}/download', [AdminProcessActionDocumentController::class, 'download'])
        ->whereNumber('mediaId');
    Route::put('media/{mediaId}/organizations', [AdminProcessActionDocumentController::class, 'syncOrganizations'])
        ->whereNumber('mediaId');
    Route::delete('media/{mediaId}', [AdminProcessActionDocumentController::class, 'destroy'])
        ->whereNumber('mediaId');
    Route::get('processes/{id}/instances', [AdminProcessInstancesController::class, 'index'])->whereUuid('id');
    Route::get('processes/{id}/alert-keywords', [AdminProcessActionController::class, 'alertKeywords'])->whereUuid('id');
    Route::get('processes/{id}/alert-keyword-stats', [AdminProcessActionController::class, 'alertKeywordStats'])->whereUuid('id');
    Route::get('processes/import-history', [AdminProcessImportHistoryController::class, 'index']);
    Route::get('processes/export-history', [AdminProcessExportHistoryController::class, 'index']);
    Route::post('processes/export', [AdminProcessExportController::class, 'store'])
        ->name('processes.export');
    Route::get('processes/exports/{processExport}', [AdminProcessExportController::class, 'show'])
        ->whereUuid('processExport')
        ->name('processes.exports.show');
    Route::post('processes/exports/{processExport}/rerun', [AdminProcessExportController::class, 'rerun'])
        ->whereUuid('processExport')
        ->name('processes.exports.rerun');
    Route::get('processes/exports/{processExport}/download', [AdminProcessExportController::class, 'download'])
        ->whereUuid('processExport')
        ->name('processes.exports.download');
    Route::get('processes/manual-registration-requests', [AdminManualRegistrationRequestController::class, 'index']);
    Route::post('processes/manual-registration-requests/{id}/register', [AdminManualRegistrationRequestController::class, 'register'])
        ->whereUuid('id');
    Route::patch('processes/manual-registration-requests/{id}', [AdminManualRegistrationRequestController::class, 'updateStatus'])
        ->whereUuid('id');
    Route::post('processes/import', [ProcessImportController::class, 'import']);
    Route::post('processes/private-import', [PrivateProcessExcelImportController::class, 'import']);
    Route::post('processes/actuaciones-import', [ProcessActuacionesImportController::class, 'import']);
});
