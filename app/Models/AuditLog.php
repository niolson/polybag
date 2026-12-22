<?php

namespace App\Models;

use App\Enums\AuditAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property array<string, mixed>|null $metadata
 */
class AuditLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'action',
        'auditable_type',
        'auditable_id',
        'old_values',
        'new_values',
        'metadata',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'action' => AuditAction::class,
            'old_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Record an audit log entry, resolving user and IP from context.
     *
     * @param  int|null  $userId  Override the authenticated user (e.g. for queue jobs)
     * @param  bool  $system  Record no user and no IP at all, even inside an
     *                        authenticated request: PolyBag itself did this, not the
     *                        person signed in
     */
    public static function record(
        AuditAction $action,
        ?Model $auditable = null,
        array $oldValues = [],
        array $newValues = [],
        array $metadata = [],
        ?int $userId = null,
        bool $system = false,
    ): static {
        return static::create(self::rowFor($action, $auditable, $oldValues, $newValues, $metadata, $userId, $system));
    }

    /**
     * Record many entries in one insert, for work that writes in volume. Each
     * row is what {@see record()} would write. No model events fire.
     *
     * @param  list<array{action: AuditAction, auditable?: ?Model, oldValues?: array<string, mixed>, newValues?: array<string, mixed>, metadata?: array<string, mixed>}>  $entries
     */
    public static function recordMany(array $entries, ?int $userId = null, bool $system = false): void
    {
        if ($entries === []) {
            return;
        }

        $createdAt = (new self)->freshTimestampString();

        // `insert()` applies no casts and sets no timestamp. Filling a model
        // applies the casts, once; the timestamp is added here.
        static::query()->insert(array_map(fn (array $entry): array => [
            ...(new self)->fill(self::rowFor(
                $entry['action'],
                $entry['auditable'] ?? null,
                $entry['oldValues'] ?? [],
                $entry['newValues'] ?? [],
                $entry['metadata'] ?? [],
                $userId,
                $system,
            ))->getAttributes(),
            'created_at' => $createdAt,
        ], $entries));
    }

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private static function rowFor(
        AuditAction $action,
        ?Model $auditable,
        array $oldValues,
        array $newValues,
        array $metadata,
        ?int $userId,
        bool $system,
    ): array {
        $ipAddress = null;

        if (! $system) {
            try {
                $ipAddress = request()->ip();
            } catch (\Throwable) {
                // Console or queue context — no request available
            }
        }

        return [
            'user_id' => $system ? null : ($userId ?? auth()->id()),
            'action' => $action,
            'auditable_type' => $auditable ? $auditable->getMorphClass() : null,
            // A string, as the column is (`Setting` has a string key), so an
            // exact match on it never depends on the database casting.
            'auditable_id' => $auditable !== null ? (string) $auditable->getKey() : null,
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'metadata' => $metadata ?: null,
            'ip_address' => $ipAddress,
        ];
    }
}
