<?php

declare(strict_types=1);

namespace Src\Domain\User\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Src\Domain\Shared\Enums\BlindIndexType;
use Src\Domain\Shared\Traits\HasBinaryUuid;
use Src\Domain\Shared\Traits\HasBlindIndexes;
use Src\Domain\Shared\Traits\Uuid;
use Src\Domain\User\Enums\UserStatus;
use Src\Domain\User\QueryBuilders\UserQueryBuilder;

/**
 * @property-read string $id
 * @property-read string $name
 * @property-read string $last_name
 * @property-read string $phone
 * @property-read string $address
 * @property-read string $slug
 * @property-read string $email
 * @property-read string $password
 * @property-read string|null $google_2fa_secret
 * @property-read bool $google_2fa_enabled
 * @property-read UserStatus $state
 * @property-read string|null $remember_token
 * @property-read Carbon|null $email_verified_at
 * @property-read Carbon $created_at
 * @property-read Carbon $updated_at
 *
 * @method static UserQueryBuilder query()
 * @method UserQueryBuilder active()
 * @method UserQueryBuilder inactive()
 * @method UserQueryBuilder whereEmail(string $email)
 * @method UserQueryBuilder whereSlug(string $slug)
 */
class User extends Authenticatable
{
    use HasApiTokens;
    use HasBinaryUuid;
    use HasBlindIndexes;
    use HasFactory;
    use HasRoles;
    use Notifiable;
    use Uuid;

    protected $keyType = 'string';

    public $incrementing = false;

    const ACTIVE = 'active';

    const INACTIVE = 'inactive';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'last_name',
        'phone',
        'address',
        'slug',
        'email',
        'password',
        'state',
        'google_2fa_secret',
        'google_2fa_enabled',
        'email_verified_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'google_2fa_secret',
        'email_hash',
    ];

    /**
     * @return array<string, BlindIndexType>
     */
    public function blindIndexes(): array
    {
        return [
            'email' => BlindIndexType::EMAIL,
        ];
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * @param  Builder  $query
     */
    public function newEloquentBuilder(mixed $query): UserQueryBuilder
    {
        return new UserQueryBuilder($query);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email' => 'encrypted',
            'phone' => 'encrypted',
            'address' => 'encrypted',
            'google_2fa_secret' => 'encrypted',
            'state' => UserStatus::class,
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'google_2fa_enabled' => 'boolean',
        ];
    }

    /**
     * Get the email address that should be used for verification.
     */
    public function getEmailForVerification(): string
    {
        return $this->email;
    }

    /**
     * Determine if the user has verified their email address.
     */
    public function hasVerifiedEmail(): bool
    {
        return ! is_null($this->email_verified_at);
    }

    /**
     * Mark the given user's email as verified.
     */
    public function markEmailAsVerified(): bool
    {
        return $this->update([
            'email_verified_at' => now(),
        ]);
    }

    /**
     * Get the guard name for the model.
     * Used by Spatie Permission to determine which guard to use.
     */
    public function getGuardName(): string
    {
        return 'admin';
    }
}
