<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Services;

use Src\Application\AppUser\Process\Notifications\AppUserProcessExportFinishedNotification;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\Process\Models\ProcessExport;

readonly class NotifyAppUserProcessExportFinishedService
{
    public function handle(ProcessExport $export): void
    {
        if (! $export->requested_by) {
            return;
        }

        $appUser = AppUser::query()->find($export->requested_by);
        if (! $appUser instanceof AppUser) {
            return;
        }

        $appUser->notify(new AppUserProcessExportFinishedNotification($export));
    }
}
