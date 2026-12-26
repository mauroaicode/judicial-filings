<?php

declare(strict_types=1);

namespace Src\Domain\Shared\Support;

use Src\Domain\AiChat\Models\AiChatMessage;
use Src\Domain\AppUser\Models\AppUser;
use Src\Domain\AppUser\Models\AppUserDailyActivity;
use Src\Domain\Notification\Models\OrganizationNotificationChannel;
use Src\Domain\Notification\Models\ValidatedNotificationEmail;
use Src\Domain\Organization\Models\Organization;
use Src\Domain\Process\Models\ManualRegistrationRequest;
use Src\Domain\Process\Models\Process;
use Src\Domain\Process\Models\ProcessSubject;
use Src\Domain\Shared\Enums\BlindIndexType;
use Src\Domain\User\Models\User;

/**
 * Single source of truth for every encrypted column and blind index across NotiJudicial.
 * Consumed by security Artisan commands (`security:encrypt-existing-data`, `security:reencrypt`,
 * `security:rebuild-blind-indexes`) and `EncryptedAttributesArchitectureTest`.
 */
final class EncryptedColumnsRegistry
{
    /**
     * @return list<array{
     *     table: string,
     *     model: class-string,
     *     columns: array<string, BlindIndexType|null>,
     *     token_index_column?: string
     * }>
     */
    public static function definitions(): array
    {
        return [
            [
                'table' => 'users',
                'model' => User::class,
                'columns' => [
                    'email' => BlindIndexType::EMAIL,
                    'phone' => null,
                    'address' => null,
                    'google_2fa_secret' => null,
                ],
            ],
            [
                'table' => 'app_users',
                'model' => AppUser::class,
                'columns' => [
                    'email' => BlindIndexType::EMAIL,
                    'identification' => BlindIndexType::DOCUMENT,
                    'google_2fa_secret' => null,
                ],
            ],
            [
                'table' => 'organizations',
                'model' => Organization::class,
                'columns' => [
                    'identification' => BlindIndexType::DOCUMENT,
                    'phone' => BlindIndexType::PHONE,
                    'email' => BlindIndexType::EMAIL,
                    'address' => null,
                    'contact_person' => null,
                ],
            ],
            [
                'table' => 'organization_notification_channels',
                'model' => OrganizationNotificationChannel::class,
                'columns' => [
                    'channel_value' => BlindIndexType::CHANNEL_VALUE,
                ],
            ],
            [
                'table' => 'validated_notification_emails',
                'model' => ValidatedNotificationEmail::class,
                'columns' => [
                    'email' => BlindIndexType::EMAIL,
                ],
            ],
            [
                'table' => 'process_subjects',
                'model' => ProcessSubject::class,
                'columns' => [
                    'identification' => BlindIndexType::DOCUMENT,
                    'name_or_business_name' => null,
                ],
                'token_index_column' => 'name_or_business_name',
            ],
            [
                'table' => 'processes',
                'model' => Process::class,
                'columns' => [
                    'litigants' => null,
                ],
            ],
            [
                'table' => 'manual_registration_requests',
                'model' => ManualRegistrationRequest::class,
                'columns' => [
                    'plaintiffs' => null,
                    'defendants' => null,
                    'other_subjects' => null,
                ],
            ],
            [
                'table' => 'ai_chat_messages',
                'model' => AiChatMessage::class,
                'columns' => [
                    'content' => null,
                ],
            ],
            [
                'table' => 'app_user_daily_activities',
                'model' => AppUserDailyActivity::class,
                'columns' => [
                    'ip_address' => null,
                ],
            ],
        ];
    }
}
