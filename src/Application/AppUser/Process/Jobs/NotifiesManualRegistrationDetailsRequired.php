<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Process\Jobs;

use Src\Domain\Notification\Notifications\ManualRegistrationDetailsRequiredNotification;
use Src\Domain\Process\Enums\ManualRegistrationRequestReason;
use Src\Domain\Process\Enums\ProcessLawyerRole;

trait NotifiesManualRegistrationDetailsRequired
{
    private function notifyLawyerToCompleteManualRegistration(
        ManualRegistrationRequestReason $reason,
        ?ProcessLawyerRole $lawyerRole,
    ): void {
        $this->updateLogStatus('failed', __('process.manual_registration_details_required'));

        $this->appUser->notify(new ManualRegistrationDetailsRequiredNotification(
            $this->processNumber,
            $reason,
            $lawyerRole ?? $this->lawyerRole,
        ));
    }
}
