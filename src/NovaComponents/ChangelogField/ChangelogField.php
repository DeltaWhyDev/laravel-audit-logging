<?php

namespace DeltaWhyDev\AuditLog\NovaComponents\ChangelogField;

use DeltaWhyDev\AuditLog\Enums\AuditAction;
use DeltaWhyDev\AuditLog\Models\AuditLog;
use DeltaWhyDev\AuditLog\Services\Audit\AuditLogger;
use DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Nova\Fields\Field;
use Laravel\Nova\Nova;

class ChangelogField extends Field
{
    /**
     * The field's component.
     */
    public $component = 'changelog-field';

    private const CREATION_TOLERANCE_SECONDS = 60;

    /**
     * Field label configuration
     */
    protected array $fieldLabels = [];

    protected ?string $entityType = null;

    protected string|int|null $entityId = null;

    protected int $perPage = 25;

    protected bool $showPagination = true;

    protected bool $alwaysExpanded = false;

    /** @var (Closure(mixed): array<string, array<int, int|string>>)|null */
    protected ?Closure $relatedEntries = null;

    /**
     * Create a new field.
     */
    public function __construct($name = 'Changelog', $attribute = null)
    {
        parent::__construct($name, $attribute);
        $this->hideFromIndex();
        $this->hideWhenCreating();
        $this->hideWhenUpdating();
    }

    /**
     * Set field labels for attribute names
     */
    public function fieldLabels(array $labels): self
    {
        $this->fieldLabels = $labels;

        return $this;
    }

    /**
     * Set entity type and ID (auto-detected if not set)
     */
    public function forEntity(string $entityType, string|int $entityId): self
    {
        $this->entityType = $entityType;
        $this->entityId = $entityId;

        return $this;
    }

    /**
     * Also list the entries of other entities that belong to this one (e.g. reports raised on it):
     * the callback gets the resource and returns their ids per entity type.
     */
    public function withRelatedEntries(Closure $relatedEntries): self
    {
        $this->relatedEntries = $relatedEntries;

        return $this;
    }

    /**
     * Set items per page
     */
    public function perPage(int $perPage): self
    {
        $this->perPage = $perPage;

        return $this;
    }

    /**
     * Disable pagination
     */
    public function withoutPagination(): self
    {
        $this->showPagination = false;

        return $this;
    }

    /**
     * Set the field to be always expanded
     */
    public function alwaysExpanded(bool $alwaysExpanded = true): self
    {
        $this->alwaysExpanded = $alwaysExpanded;

        return $this;
    }

    /**
     * Resolve the field's value.
     */
    public function resolve($resource, $attribute = null): void
    {
        // If a custom resolution callback is defined (e.g. via resolveUsing), use it
        // This allows passing specific data (like a single log entry) instead of querying
        if ($this->resolveCallback) {
            parent::resolve($resource, $attribute);

            return;
        }

        // Auto-detect entity if not set
        if (! $this->entityType) {
            $this->entityType = \DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver::resolveEntityType($resource);
        }
        if (! $this->entityId) {
            $this->entityId = $resource->id;
        }

        // Guard: if the resource has no ID (e.g. during creation), bail early.
        // This can happen when Tabs resolves all field instances including detail-only
        // fields for structural purposes, even in create/update contexts.
        if (! $this->entityId) {
            $this->value = collect();

            return;
        }

        // Load audit logs
        $related = $this->relatedEntries ? array_filter(($this->relatedEntries)($resource)) : [];

        $isOwnRecord = $resource instanceof Model
            && (string) $resource->id === (string) $this->entityId
            && $this->entityType === ResourceResolver::resolveEntityType($resource);
        $createdAt = $isOwnRecord ? ($resource->created_at ?? null) : null;

        $query = AuditLog::query()
            ->where(function (Builder $query) use ($related, $createdAt): void {
                // An id can be given again once its record has left the table: an entry older than the record
                // belongs to the earlier record. The tolerance keeps the entry written on creation.
                $query->where(fn (Builder $query) => $query->forEntity($this->entityType, $this->entityId)
                    ->when($createdAt instanceof CarbonInterface, fn (Builder $query) => $query
                        ->where('created_at', '>=', $createdAt->copy()->subSeconds(self::CREATION_TOLERANCE_SECONDS))));

                foreach ($related as $entityType => $ids) {
                    $query->orWhere(fn (Builder $query) => $query
                        ->whereIn('entity_type', ResourceResolver::entityTypeCandidates($entityType))
                        ->whereIn('entity_id', $ids));
                }
            })
            ->withoutHiddenOnlyUpdates(byId: false)
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit($this->perPage);

        $logs = $query->get()
            ->map(fn (AuditLog $log): array => $this->formatterFor($log)->formatLog($log));

        $this->value = $logs;
    }

    /**
     * A related entry is named, linked and labelled as its own entity.
     */
    private function formatterFor(AuditLog $log): self
    {
        $isOwnEntry = (string) $log->entity_id === (string) $this->entityId
            && in_array($log->entity_type, ResourceResolver::entityTypeCandidates((string) $this->entityType), true);

        return $isOwnEntry ? $this : (clone $this)->forEntity($log->entity_type, $log->entity_id);
    }

    /**
     * Format log entry for display
     */
    /**
     * Format log entry for display
     */
    /**
     * Format log entry for display
     */
    public function formatLog(AuditLog $log): array
    {
        // Auto-set entity context if missing (crucial when used in AuditLog resource)
        if (! $this->entityType) {
            $this->entityType = $log->entity_type;
            $this->entityId = $log->entity_id;
        }

        // Get actor info
        $actorName = $this->getActorName($log);
        $actorUrl = $this->getActorUri($log);

        // Generate dynamic summary
        $summary = $this->generateSummary($log);

        return [
            'id' => $log->id,
            'summary' => $summary,
            'action' => $log->action instanceof AuditAction
                ? $log->action->value()
                : (string) $log->action,
            'action_label' => $log->action instanceof AuditAction
                ? $log->action->label()
                : (string) $log->action,
            'actor' => $actorName,
            'actor_id' => $log->actor_id,
            'actor_url' => $actorUrl,
            'entity_name' => $this->getEntityDisplayName($this->entityType, $this->entityId),
            'entity_id' => $this->entityId,
            'entity_url' => $this->getNovaResourceUri($this->entityType, $this->entityId),
            'audit_log_resource_uri' => 'audit-logs', // Standard URI key for audit logs
            'timestamp' => $log->created_at->copy()->setTimezone(Nova::resolveUserTimezone(request()) ?? config('app.timezone'))->format('Y-m-d H:i:s'),
            'attributes' => array_merge($this->formatContext($log->metadata ?? []), $this->formatAttributes($log->attributes ?? [])),
            'relations' => $this->formatRelations($log->relations ?? []),
            'metadata' => $log->metadata ?? [],
        ];
    }

    /**
     * Generate dynamic summary string
     */
    protected function generateSummary(AuditLog $log): string
    {
        $parts = [];

        // List only fields that actually render a change. formatAttributes()
        // drops no-op diffs (e.g. cast-vs-raw phantom enum values stored as
        // old==new), keeping the summary in sync with the detail rows.
        $changedAttributes = $this->formatAttributes($log->attributes ?? []);
        if (! empty($changedAttributes)) {
            $fieldLabels = array_values(array_unique(array_map(function ($attribute) {
                return $attribute['label'];
            }, $changedAttributes)));

            // Limit to 3 fields then add "..."
            if (count($fieldLabels) > 3) {
                $fieldLabels = array_slice($fieldLabels, 0, 3);
                $fieldLabels[] = '...';
            }

            if (! empty($fieldLabels)) {
                $parts[] = 'Modified: '.implode(', ', $fieldLabels);
            }
        }

        // Check relations
        if (! empty($log->relations)) {
            $relations = array_keys($log->relations);
            $relationLabels = array_map(function ($relation) {
                return $this->formatFieldName($relation);
            }, $relations);

            // Limit to 3 relations then add "..."
            if (count($relationLabels) > 3) {
                $relationLabels = array_slice($relationLabels, 0, 3);
                $relationLabels[] = '...';
            }

            if (! empty($relationLabels)) {
                $parts[] = 'Relations: '.implode(', ', $relationLabels);
            }
        }

        // The model's summary is the entry's own title line: repeating it in brackets reads as
        // a change. The view hides this text.
        if (empty($parts)) {
            return 'No changes detailed';
        }

        $summaryText = implode(' | ', $parts);

        if (mb_strlen($summaryText) > 30) {
            return mb_substr($summaryText, 0, 27).'...';
        }

        return $summaryText;
    }

    /**
     * Get actor name
     */
    protected function getActorName(AuditLog $log): string
    {
        return ResourceResolver::getActorDisplayName($log->actor_id);
    }

    /**
     * Get actor URI (full URL)
     */
    protected function getActorUri(AuditLog $log): ?string
    {
        $userModel = ResourceResolver::getUserModel();

        if ($log->actor_id) {
            return $this->getNovaResourceUri($userModel, $log->actor_id);
        }

        return null;
    }

    /**
     * Get Nova resource URI for an entity (Full Path)
     */
    protected function getNovaResourceUri(string $entityType, string|int $entityId): ?string
    {
        return ResourceResolver::getNovaResourceUri($entityType, $entityId);
    }

    /**
     * Format attributes with custom labels
     */
    protected function formatAttributes(array $attributes): array
    {
        $formatted = [];
        $context = [
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'attributes' => $attributes,
        ];

        $hiddenFields = ResourceResolver::hiddenFields((string) $this->entityType);

        foreach ($attributes as $field => $change) {
            // Reset per-iteration variables to prevent carry-over from previous field
            $oldVal = null;
            $newVal = null;
            $diff = null;

            if (in_array($field, $hiddenFields)) {
                continue;
            }

            $label = $this->fieldLabels[$field]
                ?? config("audit-log.relational_links.{$field}.label")
                ?? config("audit-log.field_labels.{$field}", null)
                ?? $this->formatFieldName($field);

            $old = $change['old'] ?? null;
            $new = $change['new'] ?? null;

            // Check for transformer
            $transformer = $this->getTransformer($this->entityType, $field);

            if ($transformer) {
                $diff = $transformer->transformDiff($old, $new, $context);

                if (is_array($diff)) {
                    // Handle flattened diffs
                    foreach ($diff as $changeItem) {
                        $oldItem = $changeItem['old'] ?? 'null';
                        $newItem = $changeItem['new'] ?? 'null';

                        if ($oldItem === $newItem) {
                            continue;
                        }

                        $formatted[] = [
                            'field' => $field, // Keep original field for reference
                            'label' => $changeItem['label'],
                            'old' => $oldItem,
                            'new' => $newItem,
                            'old_is_empty' => is_null($changeItem['old'] ?? null) || $oldItem === 'null' || (is_string($oldItem) && str_contains($oldItem, 'text-gray-500 italic">None</span>')),
                            'new_is_empty' => is_null($changeItem['new'] ?? null) || $newItem === 'null' || (is_string($newItem) && str_contains($newItem, 'text-gray-500 italic">None</span>')),
                            'is_diff_row' => true,
                            'is_raw_html' => $changeItem['is_raw_html'] ?? false,
                        ];
                    }

                    continue;
                }

                $oldVal = $transformer->transform($old, 'old', $context);
                $newVal = $transformer->transform($new, 'new', $context);
            } else {
                $diff = null;
                $linkConfig = config("audit-log.relational_links.{$field}");

                if ($linkConfig && isset($linkConfig['model'])) {
                    $oldVal = $this->formatRelationLink($old, $linkConfig, 'old');
                    $newVal = $this->formatRelationLink($new, $linkConfig, 'new');
                } else {
                    // Try to use the underlying model's cast mechanism if class exists
                    $usedDummyModel = false;
                    if ($this->entityType) {
                        $entityClass = \DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver::resolveEntityClass($this->entityType);
                        if (class_exists($entityClass)) {
                            try {
                                $dummyModel = new $entityClass;

                                $dummyModel->setAttribute($field, $old);
                                $oldVal = $this->formatValue($dummyModel->getAttribute($field), $field, $dummyModel);

                                $dummyModel->setAttribute($field, $new);
                                $newVal = $this->formatValue($dummyModel->getAttribute($field), $field, $dummyModel);

                                $usedDummyModel = true;
                            } catch (\Throwable $e) {
                                // Fallback mechanism if dummy model initialization fails
                            }
                        }
                    }

                    if (is_null($oldVal) && is_null($newVal)) {
                        $oldVal = $this->formatValue($old, $field);
                        $newVal = $this->formatValue($new, $field);
                    }
                }
            }

            // Skip entries that resulted in the exact same rendered value (e.g. "All Allowed" -> "All Allowed")
            if ($oldVal === $newVal) {
                continue;
            }

            $formatted[] = [
                'field' => $field,
                'label' => $label,
                'old' => $oldVal,
                'new' => $newVal,
                'old_is_empty' => is_null($old) || is_null($oldVal) || $oldVal === 'null' || (is_string($oldVal) && str_contains($oldVal, 'text-gray-500 italic">None</span>')) || $oldVal === '',
                'new_is_empty' => is_null($new) || is_null($newVal) || $newVal === 'null' || (is_string($newVal) && str_contains($newVal, 'text-gray-500 italic">None</span>')) || $newVal === '',
                'diff' => $diff, // Passed to frontend
            ];
        }

        return $formatted;
    }

    /**
     * Rows naming what an entry happened in (metadata.context: title => relation item, e.g. 'Stage' => the stage
     * a change was applied by), each a link.
     */
    protected function formatContext(array $metadata): array
    {
        $rows = [];

        foreach ($metadata['context'] ?? [] as $title => $context) {
            $item = $this->formatRelationItem($context, null);
            $name = e($item['name']);

            $rows[] = [
                'field' => 'context',
                'label' => (string) $title,
                'old' => null,
                'new' => $item['url'] ? sprintf('<a href="%s" class="link-default">%s</a>', e($item['url']), $name) : $name,
                'old_is_empty' => true,
                'new_is_empty' => false,
                'is_diff_row' => true,
                'is_raw_html' => true,
            ];
        }

        return $rows;
    }

    /**
     * One logged relation item as shown: its name (a fixed 'label' of the writer, else the live name) and link.
     *
     * @return array{id: mixed, name: string, url: string|null}
     */
    protected function formatRelationItem(mixed $item, ?string $modelClass): array
    {
        // $item could be string/int, or array ['id' => 1, 'name' => 'foo']
        $id = is_array($item) ? ($item['id'] ?? null) : $item;
        $loggedName = is_array($item) ? ($item['name'] ?? $id) : $item;
        $fixedLabel = is_array($item) ? ($item['label'] ?? null) : null;

        // The logged 'type' is authoritative: for pivot-driven relation logs the
        // relation name resolves to the pivot class (e.g. outerPackingMaterials ->
        // OuterPackingMaterial), whose table the related id does not exist in, so
        // every item would render as "(deleted)".
        $loggedType = is_array($item) ? ($item['type'] ?? null) : null;
        $itemClass = is_string($loggedType) && class_exists($loggedType) ? $loggedType : $modelClass;

        $name = $fixedLabel ?? $loggedName;
        $url = null;

        if ($itemClass && $id) {
            $url = ResourceResolver::getNovaResourceUri($itemClass, $id);

            // Prioritize actual live DB data over statically logged names if it exists;
            // a record that is gone keeps its logged name, a soft-deleted one its marked live name
            $liveName = ResourceResolver::getEntityDisplayName($itemClass, $id);
            if ($fixedLabel !== null) {
                $name = str_ends_with($liveName, ' (deleted)') ? $fixedLabel.' (deleted)' : $fixedLabel;
            } elseif ($liveName === "#{$id} (deleted)") {
                $name = $loggedName.' (deleted)';
            } elseif ($liveName !== "#{$id}") {
                $name = $liveName;
            }
        }

        return [
            'id' => $id,
            'name' => (string) $name,
            'url' => $url,
        ];
    }

    /**
     * Format relations
     */
    protected function formatRelations(array $relations): array
    {
        $formatted = [];

        foreach ($relations as $relation => $changes) {
            $modelClass = ResourceResolver::guessRelatedModelClass($relation);

            $formatItem = fn ($item) => $this->formatRelationItem($item, $modelClass);

            $formatted[] = [
                'relation' => $relation,
                'label' => $this->formatFieldName($relation),
                'added' => array_map($formatItem, $changes['added'] ?? []),
                'removed' => array_map($formatItem, $changes['removed'] ?? []),
            ];
        }

        return $formatted;
    }

    /**
     * Format field name (snake_case to Title Case)
     */
    protected function formatFieldName(string $field): string
    {
        $labels = config('audit-log.field_labels', []);
        if (isset($labels[$field])) {
            return $labels[$field];
        }

        return str_replace('_', ' ', ucwords($field, '_'));
    }

    /**
     * Format value for display
     */
    protected function formatValue($value, ?string $fieldName = null, ?\Illuminate\Database\Eloquent\Model $model = null): string
    {
        if (is_null($value)) {
            return 'null';
        }

        $isBoolField = is_bool($value) || ($model && $fieldName && AuditLogger::isBooleanField($fieldName, $model));

        if ($isBoolField) {
            $formatted = AuditLogger::formatBoolean($value, $fieldName);
            // Icon style — wrap with colored span so the Vue v-html renders it correctly
            if (isset($formatted['color'])) {
                $colorClass = $formatted['color'] === 'green'
                    ? 'text-green-600 dark:text-green-400'
                    : 'text-red-600 dark:text-red-400';
                return '<span class="font-semibold ' . $colorClass . '">' . e($formatted['display']) . '</span>';
            }
            // Text style — plain label
            return e((string) $formatted['display']);
        }

        // Handle Date Formats
        if ($fieldName && !empty($value)) {
            $dateFormats = config('audit-log.date_field_formats', []);
            if (array_key_exists($fieldName, $dateFormats)) {
                try {
                    $date = $value instanceof \DateTimeInterface
                        ? $value
                        : \Carbon\Carbon::parse($value);

                    return e($date->format($dateFormats[$fieldName]));
                } catch (\Throwable $e) {
                    // Fallback to standard rendering if parsing fails
                }
            }
        }

        // Handle Enum logic natively via AuditLogger logic
        if ($model && $fieldName && AuditLogger::isEnumField($fieldName, $model)) {
            $formatted = AuditLogger::formatEnum($value, $fieldName, $model);
            if (is_array($formatted) && isset($formatted['display'])) {
                return e((string) $formatted['display']);
            }
        }

        // The Vue field prints old and new values as HTML: a value a user typed must arrive as text.
        if (is_array($value)) {
            return e(json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return e((string) $value);
    }

    /**
     * Format relation as HTML link
     */
    protected function formatRelationLink($id, array $config, string $type = 'new'): string
    {
        if (! $id) {
            return '<span class="text-gray-500 italic">None</span>';
        }

        $modelClass = $config['model'] ?? null;
        if (! $modelClass || ! class_exists($modelClass)) {
            return e('#'.$id);
        }

        $model = ResourceResolver::findEntity($modelClass, $id);

        $name = null;
        if ($model) {
            $displayField = $config['display_field'] ?? 'name';
            $name = $model->{$displayField} ?? null;
        }

        if (! $name) {
            $name = class_basename($modelClass).' #'.$id;
        }

        if (! $model || (method_exists($model, 'trashed') && $model->trashed())) {
            $name .= ' (deleted)';
        }

        $resource = $config['resource'] ?? null;
        if ($resource) {
            $url = '/nova/resources/'.$resource.'/'.$id;

            $colorClasses = $type === 'old'
                ? 'text-red-800 dark:text-red-200 hover:text-red-900 dark:hover:text-red-100'
                : 'link-default text-primary-500 hover:text-primary-600';

            return sprintf('<a href="%s" class="font-semibold %s">%s</a>', e($url), $colorClasses, e($name));
        }

        return e($name);
    }

    /**
     * Prepare the field for JSON serialization.
     */
    public function jsonSerialize(): array
    {
        return array_merge(parent::jsonSerialize(), [
            'fieldLabels' => $this->fieldLabels,
            'perPage' => $this->perPage,
            'showPagination' => $this->showPagination,
            'alwaysExpanded' => $this->alwaysExpanded,
        ]);
    }

    /**
     * Get transformer for a field
     */
    protected function getTransformer(?string $entityType, string $field): ?\DeltaWhyDev\AuditLog\Transformers\BaseTransformer
    {
        if (! $entityType) {
            return null;
        }

        $transformers = config('audit-log.transformers', []);

        // entity_type may be stored as a morph alias or a FQCN, and config keys may use
        // either form — match against every equivalent candidate.
        foreach (ResourceResolver::entityTypeCandidates($entityType) as $candidate) {
            $transformerClass = $transformers[$candidate][$field] ?? null;

            if ($transformerClass && class_exists($transformerClass)) {
                return new $transformerClass;
            }
        }

        return null;
    }

    /**
     * Get human-readable display name for an entity
     */
    /**
     * A name field cast to an enum (e.g. a report title) is shown by its text.
     */
    private function enumText(mixed $value): mixed
    {
        if (! $value instanceof \UnitEnum) {
            return $value;
        }

        foreach (['label', 'text'] as $method) {
            if (method_exists($value, $method)) {
                return $value->{$method}();
            }
        }

        return $value instanceof \BackedEnum ? $value->value : $value->name;
    }

    protected function getEntityDisplayName(string $entityType, string|int $entityId): string
    {
        try {
            $entityClass = \DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver::resolveEntityClass($entityType);
            if (! class_exists($entityClass)) {
                return "#{$entityId}";
            }

            $entityTypeName = Str::headline(class_basename($entityClass));
            $entity = \DeltaWhyDev\AuditLog\Services\Audit\ResourceResolver::findEntity($entityClass, $entityId);

            if (! $entity) {
                return "{$entityTypeName}: #{$entityId} (deleted)";
            }

            $deletedMark = method_exists($entity, 'trashed') && $entity->trashed() ? ' (deleted)' : '';

            // Try the configured field, then common name fields in order of preference
            $nameFields = ResourceResolver::nameFields($entityType, ['name', 'title', 'label', 'code', 'reference', 'ref', 'email', 'identifier']);

            foreach ($nameFields as $field) {
                if (isset($entity->{$field}) && ! empty($entity->{$field})) {
                    $value = $this->enumText($entity->{$field});
                    // Truncate long names
                    if (strlen($value) > 30) {
                        $value = mb_strcut($value, 0, 27).'...';
                    }

                    return "{$entityTypeName}: {$value}{$deletedMark}";
                }
            }

            // Fall back to entity type with ID
            return "{$entityTypeName}: #{$entityId}{$deletedMark}";
        } catch (\Throwable $e) {
            return ''; // Return empty string instead of ID to avoid "#123" if lookup fails
        }
    }
}
