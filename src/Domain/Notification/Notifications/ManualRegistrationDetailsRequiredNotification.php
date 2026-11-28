<?php

declare(strict_types=1);

namespace Src\Domain\Notification\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Src\Domain\Process\Enums\ManualRegistrationRequestReason;
use Src\Domain\Process\Enums\ProcessLawyerRole;

/**
 * Tells the lawyer that an async alta needs subjects / process class before ops review.
 */
class ManualRegistrationDetailsRequiredNotification extends Notification implements ShouldBroadcast, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $processNumber,
        public ManualRegistrationRequestReason $reason,
        public ?ProcessLawyerRole $lawyerRole = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    /**
     * @return array<string, string>
     */
    public function viaQueues(): array
    {
        return [
            'database' => 'notifications',
            'broadcast' => 'notifications',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        return $this->payload();
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return (new BroadcastMessage($this->payload()))->onQueue('notifications');
    }

    public function broadcastType(): string
    {
        return 'ManualRegistrationDetailsRequired';
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'title' => __('process.manual_registration_details_required_title'),
            'description' => __('process.manual_registration_details_required_description', [
                'number' => $this->processNumber,
            ]),
            'type' => 'manual-registration-details-required',
            'id' => $this->processNumber,
            'process_number' => $this->processNumber,
            'status' => 'manual_registration_required',
            'reason' => $this->reason->value,
            'reason_label' => $this->reason->label(),
            'lawyer_role' => $this->lawyerRole?->value,
            'requires_details' => true,
        ];
    }
}
