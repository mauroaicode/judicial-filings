<?php

declare(strict_types=1);

namespace Src\Application\AppUser\Profile\Data;

use Closure;
use Spatie\LaravelData\Attributes\Validation\Confirmed;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Src\Application\Shared\Traits\TranslatableDataAttributesTrait;
use Src\Domain\AppUser\Models\AppUser;

class UpdateProfileData extends Data
{
    use TranslatableDataAttributesTrait;

    public function __construct(
        #[Required]
        public string $name,

        #[Required]
        public string $last_name,

        #[Required]
        public string $email,

        #[Required]
        public string $identification,

        #[Nullable, Min(8), Confirmed]
        public ?string $password = null,
    ) {}

    public static function rules(): array
    {
        $appUserId = auth()->id();

        return [
            'email' => [
                'required',
                'email',
                static function (string $attribute, mixed $value, Closure $fail) use ($appUserId): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $exists = AppUser::query()
                        ->withEmail($value)
                        ->when($appUserId !== null, fn ($q) => $q->where('id', '!=', $appUserId))
                        ->exists();

                    if ($exists) {
                        $fail(__('validation.unique', ['attribute' => __('data.email')]));
                    }
                },
            ],
            'identification' => [
                'required',
                static function (string $attribute, mixed $value, Closure $fail) use ($appUserId): void {
                    if (! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $exists = AppUser::query()
                        ->withIdentification($value)
                        ->when($appUserId !== null, fn ($q) => $q->where('id', '!=', $appUserId))
                        ->exists();

                    if ($exists) {
                        $fail(__('validation.unique', ['attribute' => __('data.identification')]));
                    }
                },
            ],
        ];
    }
}
