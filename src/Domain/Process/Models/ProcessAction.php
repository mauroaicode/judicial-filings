<?php

declare(strict_types=1);

namespace Src\Domain\Process\Models;

use Database\Factories\ProcessActionFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Src\Domain\Media\Models\Media;
use Src\Domain\Process\QueryBuilders\ProcessActionQueryBuilder;
use Src\Domain\Shared\Traits\HasBinaryUuid;
use Src\Domain\Shared\Traits\Uuid;

/**
 * @property-read string $id
 * @property-read string $process_id
 * @property-read int $action_registration_id
 * @property-read int $cons_action
 * @property-read Carbon $action_date
 * @property-read string $action
 * @property-read bool $is_alert
 * @property-read string|null $annotation
 * @property-read Carbon|null $start_date
 * @property-read Carbon|null $end_date
 * @property-read Carbon $registration_date
 * @property-read Carbon|null $removed_from_judicial_branch_at
 * @property-read string|null $removed_from_judicial_branch_by
 * @property-read string|null $removed_from_judicial_branch_reason
 * @property-read Carbon $created_at
 * @property-read Carbon $updated_at
 * @property-read Process $process
 * @property-read Collection<int, ProcessActionAlertHighlight> $alertHighlights
 * @property-read Collection<int, AlertActionKeyword> $alertActionKeywords
 * @property-read Collection<int, Media> $media
 *
 * @method static ProcessActionQueryBuilder query()
 * @method ProcessActionQueryBuilder whereProcess(string $processId)
 * @method ProcessActionQueryBuilder whereActionRegistrationId(int $actionRegistrationId)
 * @method ProcessActionQueryBuilder whereProcessAndRegistrationId(string $processId, int $actionRegistrationId)
 * @method ProcessActionQueryBuilder orderedByActionDate()
 * @method ProcessActionQueryBuilder orderedByRegistrationDate()
 * @method ProcessActionQueryBuilder orderedByConsActionDesc()
 */
class ProcessAction extends Model implements HasMedia
{
    use HasBinaryUuid;
    use HasFactory;
    use InteractsWithMedia;
    use Uuid;

    protected $table = 'process_actions';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'process_id',
        'action_registration_id',
        'cons_action',
        'action_date',
        'action',
        'annotation',
        'start_date',
        'end_date',
        'registration_date',
        'removed_from_judicial_branch_at',
        'removed_from_judicial_branch_by',
        'removed_from_judicial_branch_reason',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action_date' => 'date',
            'start_date' => 'date',
            'end_date' => 'date',
            'registration_date' => 'date',
            'cons_action' => 'integer',
            'removed_from_judicial_branch_at' => 'datetime',
        ];
    }

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): ProcessActionFactory
    {
        return ProcessActionFactory::new();
    }

    /**
     * @param  Builder  $query
     */
    public function newEloquentBuilder(mixed $query): ProcessActionQueryBuilder
    {
        return new ProcessActionQueryBuilder($query);
    }

    /**
     * Get the process that owns the action.
     *
     * @return BelongsTo<Process, $this>
     */
    public function process(): BelongsTo
    {
        return $this->belongsTo(Process::class, 'process_id');
    }

    /**
     * Get the alert highlights (position of keyword in text) for this action.
     *
     * @return HasMany<ProcessActionAlertHighlight, $this>
     */
    public function alertHighlights(): HasMany
    {
        return $this->hasMany(ProcessActionAlertHighlight::class, 'process_action_id');
    }

    /**
     * Alert keyword types linked to this action (direct relation for filtering e.g. "all actions with Apelación").
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<\Src\Domain\Process\Models\AlertActionKeyword, $this>
     */
    public function alertActionKeywords(): BelongsToMany
    {
        return $this->belongsToMany(
            AlertActionKeyword::class,
            'process_action_alert_action_keyword',
            'process_action_id',
            'alert_action_keyword_id'
        );
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(Media::COLLECTION_ACTION_DOCUMENTS)
            ->useDisk((string) config('media-library.disk_name', 'local'))
            ->acceptsMimeTypes(['application/pdf']);
    }

    protected static function booted(): void
    {
        static::creating(function (ProcessAction $model): void {
            $attrs = $model->getAttributes();

            $regRaw = $attrs['registration_date'] ?? null;
            $actRaw = $attrs['action_date'] ?? null;

            $regEmpty = $regRaw === null || $regRaw === '';
            $actEmpty = $actRaw === null || $actRaw === '';

            if ($actEmpty xor $regEmpty) {
                if ($actEmpty) {
                    $model->setAttribute('action_date', $regRaw);
                } else {
                    $model->setAttribute('registration_date', $actRaw);
                }

                return;
            }

            if ($actEmpty && $regEmpty) {
                $today = now()->toDateString();
                $model->setAttribute('action_date', $today);
                $model->setAttribute('registration_date', $today);
            }
        });
    }
}
