<?php

namespace DeltaWhyDev\AuditLog\Models;

use Carbon\Carbon;
use DeltaWhyDev\AuditLog\Enums\AuditAction;
use DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

class AuditLog extends Model
{
    protected $table = 'audit_logs';

    public $timestamps = false;

    /**
     * Get the database connection for the model.
     *
     * @return string|null
     */
    public function getConnectionName()
    {
        return config('audit-log.connection') ?: parent::getConnectionName();
    }

    use Prunable;

    /**
     * Get the prunable model query.
     */
    public function prunable()
    {
        // Get retention days from config, default to 365
        $days = config('audit-log.pruning.retention_days', 365);

        return static::where('created_at', '<=', now()->subDays($days));
    }

    protected $fillable = [
        'entity_type',
        'entity_id',
        'action',
        'actor_id',
        'attributes',
        'relations',
        'metadata',
        'created_at',
    ];

    protected $casts = [
        'entity_id' => 'integer',
        'actor_id' => 'integer',
        'action' => AuditAction::class,
        'attributes' => 'array',
        'relations' => 'array',
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    /**
     * Scope: Filter by entity
     */
    public function scopeForEntity(Builder $query, string $entityType, int $entityId): Builder
    {
        // Records written before a model joined the entity_type_map keep its FQCN.
        return $query->whereIn('entity_type', ResourceResolver::entityTypeCandidates($entityType))
            ->where('entity_id', $entityId);
    }

    /**
     * Scope: Leave out updates that changed only fields hidden from the display (config audit-log.hidden_fields).
     * Such an entry has nothing to show; it stays stored.
     *
     * By id (the default) for a query over many entities: a NOT (... JSON ...) condition made a count read every
     * row with its JSON columns, while NOT IN over the materialised ids reads a narrow secondary index. A query
     * already narrowed to a few entities (a change log) passes false and checks only its own rows.
     */
    public function scopeWithoutHiddenOnlyUpdates(Builder $query, bool $byId = true): Builder
    {
        $hiddenOnlyUpdates = null;

        foreach (config('audit-log.hidden_fields', []) as $entityType => $hiddenFields) {
            if (empty($hiddenFields)) {
                continue;
            }

            $isHiddenOnly = fn (Builder $hiddenOnly) => $this->whereHiddenOnlyUpdate($hiddenOnly, (string) $entityType, $hiddenFields);

            if (! $byId) {
                $query->whereNot($isHiddenOnly);

                continue;
            }

            $updates = static::query()->select('id')->where($isHiddenOnly);
            $hiddenOnlyUpdates = $hiddenOnlyUpdates ? $hiddenOnlyUpdates->unionAll($updates) : $updates;
        }

        if ($hiddenOnlyUpdates !== null) {
            $query->whereNotIn('id', fn (QueryBuilder $hidden) => $hidden->select('id')->fromSub($hiddenOnlyUpdates, 'hidden_updates'));
        }

        return $query;
    }

    private function whereHiddenOnlyUpdate(Builder $query, string $entityType, array $hiddenFields): Builder
    {
        return $query->whereIn('entity_type', ResourceResolver::entityTypeCandidates($entityType))
            ->where('action', AuditAction::UPDATED->value)
            ->whereNotNull('attributes')
            ->whereRaw('JSON_LENGTH(`attributes`) > 0')
            ->whereRaw('IFNULL(JSON_CONTAINS(CAST(? AS JSON), JSON_KEYS(`attributes`)), 0) = 1', [json_encode(array_values($hiddenFields))])
            ->where(function (Builder $withoutRelations) {
                $withoutRelations->whereNull('relations')->orWhereRaw('JSON_LENGTH(`relations`) = 0');
            });
    }

    /**
     * Scope: Filter by actor
     */
    public function scopeByActor(Builder $query, int $actorId): Builder
    {
        if ($actorId !== null) {
            $query->where('actor_id', $actorId);
        }

        return $query;
    }

    /**
     * Scope: Filter by action
     */
    public function scopeByAction(Builder $query, AuditAction|string|int $action): Builder
    {
        // Handle enum, string, or integer
        if ($action instanceof AuditAction) {
            $action = $action->value;
        } elseif (is_string($action)) {
            $action = AuditAction::fromString($action)->value;
        }

        return $query->where('action', $action);
    }

    /**
     * Scope: Filter by date range
     */
    public function scopeInDateRange(Builder $query, Carbon $from, Carbon $to): Builder
    {
        return $query->whereBetween('created_at', [$from, $to]);
    }

    /**
     * Get human-readable summary
     */
    public function getSummaryAttribute(): string
    {
        $actorName = $this->getActorName();
        $entityName = $this->getEntityName();
        $entityDisplayName = ResourceResolver::getEntityDisplayName($this->entity_type, $this->entity_id);

        return sprintf(
            '%s %s %s: %s',
            $actorName,
            strtolower($this->action->label()),
            Str::headline($entityName),
            $entityDisplayName,
        );
    }

    /**
     * Get actor name
     */
    protected function getActorName(): string
    {
        return ResourceResolver::getActorDisplayName($this->actor_id);
    }

    /**
     * Get entity name (short class name)
     */
    protected function getEntityName(): string
    {
        $entityClass = ResourceResolver::resolveEntityClass($this->entity_type);
        $parts = explode('\\', $entityClass);

        return end($parts);
    }
}
