<?php

declare(strict_types=1);

namespace Src\Application\Admin\Process\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Src\Application\Admin\Process\Data\AdminProcessExportData;
use Src\Application\Admin\Process\Resources\ProcessExportResource;
use Src\Application\Admin\Process\Services\AdminProcessExportService;
use Src\Domain\User\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

readonly class AdminProcessExportController
{
    public function __construct(
        private AdminProcessExportService $exportService,
    ) {}

    public function store(
        AdminProcessExportData $data,
        Request $request,
    ): JsonResponse {
        /** @var User|null $user */
        $user = $request->user();

        $export = $this->exportService->queue($data, $user);

        return response()->json([
            'message' => 'Export queued. You will receive an in-app notification when it finishes.',
            'data' => ProcessExportResource::fromModel($export),
        ], 202);
    }

    public function show(string $processExport): JsonResponse
    {
        $export = $this->exportService->find($processExport);

        return response()->json([
            'data' => ProcessExportResource::fromModel($export),
        ]);
    }

    public function rerun(string $processExport, Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        $export = $this->exportService->rerun($processExport, $user);

        return response()->json([
            'message' => 'Export re-queued with the same filters. You will receive an in-app notification when it finishes.',
            'data' => ProcessExportResource::fromModel($export),
        ], 202);
    }

    public function download(string $processExport): StreamedResponse
    {
        $export = $this->exportService->find($processExport);

        return $this->exportService->download($export);
    }
}
