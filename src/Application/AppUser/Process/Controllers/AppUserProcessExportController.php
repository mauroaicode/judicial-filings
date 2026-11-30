<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Controllers;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Src\Application\AppUser\Process\Data\AppUserProcessExportData;
use Src\Application\AppUser\Process\Resources\AppUserProcessExportResource;
use Src\Application\AppUser\Process\Services\AppUserProcessExportService;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\Organization\Models\Organization;
use Symfony\Component\HttpFoundation\StreamedResponse;

readonly class AppUserProcessExportController
{
    public function __construct(
        private AppUserProcessExportService $exportService,
    ) {}

    public function store(AppUserProcessExportData $filters): JsonResponse
    {
        [$appUser, $organization] = $this->resolveUserAndOrganization();

        $export = $this->exportService->queue($organization, $filters, $appUser);

        return response()->json([
            'message' => __('process.export_queued'),
            'export' => AppUserProcessExportResource::fromModel($export)->toArray(),
        ], 202);
    }

    /**
     * @return LengthAwarePaginator<int, mixed>
     */
    public function index(Request $request): LengthAwarePaginator
    {
        [, $organization] = $this->resolveUserAndOrganization();

        $perPage = (int) $request->query('per_page', 15);
        $page = (int) $request->query('page', 1);

        return $this->exportService->history($organization, $perPage, $page);
    }

    public function show(string $processExport): JsonResponse
    {
        [, $organization] = $this->resolveUserAndOrganization();

        $export = $this->exportService->find($organization, $processExport);

        return response()->json([
            'export' => AppUserProcessExportResource::fromModel($export)->toArray(),
        ]);
    }

    public function rerun(string $processExport): JsonResponse
    {
        [$appUser, $organization] = $this->resolveUserAndOrganization();

        $export = $this->exportService->rerun($organization, $processExport, $appUser);

        return response()->json([
            'message' => __('process.export_queued'),
            'export' => AppUserProcessExportResource::fromModel($export)->toArray(),
        ], 202);
    }

    public function download(string $processExport): StreamedResponse
    {
        [, $organization] = $this->resolveUserAndOrganization();

        return $this->exportService->download($organization, $processExport);
    }

    /**
     * @return array{0: AppUser, 1: Organization}
     */
    private function resolveUserAndOrganization(): array
    {
        /** @var AppUser $appUser */
        $appUser = auth()->user();

        $organization = $appUser->organizations()->first();
        if (! $organization instanceof Organization) {
            abort(422, __('process.user_has_no_organization'));
        }

        return [$appUser, $organization];
    }
}
