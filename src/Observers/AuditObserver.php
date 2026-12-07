<?php

namespace DeltaWhyDev\AuditLog\Observers;

use DeltaWhyDev\AuditLog\Enums\AuditAction;
use DeltaWhyDev\AuditLog\Services\Audit\AuditLogger;
use DeltaWhyDev\AuditLog\Services\Audit\PendingAudit;
use DeltaWhyDev\AuditLog\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuditObserver
{
    /**
     * Handle the model "created" event
     */
    public function created(Model $model): void
    {
        if ($model instanceof Pivot) {
            $this->handlePivotEvent($model, 'created');

            return;
        }

        if (! $this->shouldAudit($model)) {
            return;
        }

        if (! $model->shouldLogCreated()) {
            return;
        }

        $this->logChange($model, AuditAction::CREATED, [], $model->getAttributes());

        // Notify parents
        $this->handleParentLogging($model, 'created');
    }

    /**
     * Handle the model "updated" event
     */
    public function updated(Model $model): void
    {
        if (! $this->shouldAudit($model)) {
            return;
        }

        if (! $model->shouldLogUpdated()) {
            return;
        }

        // Use RAW originals: getOriginal() returns cast values (enum objects, Carbon
        // dates) which never compare equal to the raw scalars from getAttributes(),
        // producing phantom diffs for unchanged enum/date fields.
        $original = $model->getRawOriginal();
        $changes = $model->getChanges();

        // Filter out excluded attributes
        $excluded = $model->getExcludedAttributes();
        $original = array_diff_key($original, array_flip($excluded));
        $changes = array_diff_key($changes, array_flip($excluded));

        if (empty($changes)) {
            // Check if there are relation changes
            $relationChanges = $model->relationChanges ?? null;
            if (empty($relationChanges)) {
                return; // No meaningful changes
            }
        }

        // Reconstruct old values
        $oldAttributes = [];
        foreach ($changes as $key => $newValue) {
            $oldAttributes[$key] = $original[$key] ?? null;
        }

        // Merge with all original attributes for diff calculation
        $allOldAttributes = array_merge($original, $oldAttributes);
        $allNewAttributes = $model->getAttributes();

        $this->logChange($model, AuditAction::UPDATED, $allOldAttributes, $allNewAttributes);
    }

    /**
     * Handle the model "deleted" event
     */
    public function deleted(Model $model): void
    {
        if ($model instanceof Pivot) {
            $this->handlePivotEvent($model, 'deleted');

            return;
        }

        // Notify parents BEFORE detailed audit check?
        // Or strictly if auditing is enabled for this model.
        // Let's check auditing enabled first.
        if ($this->shouldAudit($model)) {
            $this->handleParentLogging($model, 'deleted');
        }

        if (! $this->shouldAudit($model)) {
            return;
        }

        if (! $model->shouldLogDeleted()) {
            return;
        }

        $this->logChange($model, AuditAction::DELETED, $model->getAttributes(), []);
    }

    /**
     * Handle the model "restored" event
     */
    public function restored(Model $model): void
    {
        if (! $this->shouldAudit($model)) {
            return;
        }

        if (! $model->shouldLogRestored()) {
            return;
        }

        $this->logChange($model, AuditAction::RESTORED, [], $model->getAttributes());
    }

    /**
     * Log a change
     */
    protected function logChange(Model $model, AuditAction $action, array $oldAttributes, array $newAttributes): void
    {
        $this->processChange($model, $action, $oldAttributes, $newAttributes);
    }

    /**
     * Process and register the change with PendingAudit
     */
    protected function processChange(Model $model, AuditAction $action, array $oldAttributes, array $newAttributes): void
    {
        // Get sensitive fields from model
        $sensitiveFields = $model->getSensitiveFields();

        // Filter out excluded attributes before calculating diff
        $excluded = $model->getExcludedAttributes();
        $oldAttributes = array_diff_key($oldAttributes, array_flip($excluded));
        $newAttributes = array_diff_key($newAttributes, array_flip($excluded));

        $attributes = AuditLogger::calculateDiff($oldAttributes, $newAttributes, $excluded, $sensitiveFields);

        // Check if there are relation changes
        $relationChanges = $model->relationChanges ?? null;
        $formattedRelations = [];

        if (empty($attributes) && empty($relationChanges) && $action === AuditAction::UPDATED) {
            return; // No changes to log
        }

        // Format relation changes if any
        if (! empty($relationChanges)) {
            foreach ($relationChanges as $relationName => $changes) {
                $added = $this->getRelationModels($model, $relationName, $changes['added'] ?? []);
                $removed = $this->getRelationModels($model, $relationName, $changes['removed'] ?? []);

                $formattedRelations[$relationName] = [
                    'added' => $added,
                    'removed' => $removed,
                ];
            }
            // Clear relation changes
            $model->relationChanges = null;
        }

        // Register with PendingAudit
        PendingAudit::getInstance()->registerChange(
            $model,
            $action,
            $attributes,
            $formattedRelations,
        );
    }

    /**
     * Get relation models by IDs
     */
    protected function getRelationModels(Model $model, string $relation, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        try {
            if (method_exists($model, $relation)) {
                $relationInstance = $model->$relation();
                $relatedModel = $relationInstance->getRelated();

                return $relatedModel->whereIn('id', $ids)->get()->map(function ($item) {
                    return $this->formatRelationData($item);
                })->toArray();
            }
        } catch (\Exception $e) {
            // Fallback to just IDs
        }

        return array_map(fn ($id) => ['id' => $id], $ids);
    }

    /**
     * Handle pivot events by logging relation changes on parent models
     */
    protected function handlePivotEvent(Pivot $pivot, string $event): void
    {
        // A pivot can name the models its row is logged on, and the relation item to log
        // (e.g. a stage attachment logged on the real unit instead of on the stage's copy).
        if (method_exists($pivot, 'auditPivotRelations')) {
            foreach ($pivot->auditPivotRelations() as $entry) {
                if (! $this->shouldAudit($entry['model'])) {
                    continue;
                }

                PendingAudit::getInstance()->registerChange(
                    $entry['model'],
                    AuditAction::UPDATED,
                    [],
                    [
                        $entry['relation'] => [
                            'added' => $event === 'created' ? [$entry['item']] : [],
                            'removed' => $event === 'deleted' ? [$entry['item']] : [],
                        ],
                    ],
                );
            }

            return;
        }

        $parents = [];

        // Resolve parent models from pivot _id columns, trying both camelCase and snake_case method names
        $attributes = $pivot->getAttributes();
        foreach ($attributes as $key => $value) {
            if (! Str::endsWith($key, '_id')) {
                continue;
            }

            $camelRelation = Str::camel(Str::beforeLast($key, '_id'));
            $snakeRelation = Str::beforeLast($key, '_id'); // e.g. "cross_dock_outgoing"

            $resolvedRelation = null;
            foreach ([$camelRelation, $snakeRelation] as $candidate) {
                if (method_exists($pivot, $candidate)) {
                    $resolvedRelation = $candidate;
                    break;
                }
            }

            if ($resolvedRelation) {
                try {
                    $related = $pivot->$resolvedRelation;
                    if ($related instanceof Model) {
                        $parents[$resolvedRelation] = $related;
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        $parentsList = array_values($parents);
        if (empty($parentsList)) {
            return;
        }

        foreach ($parentsList as $parent) {
            // Identify the "other" side
            $others = array_filter($parentsList, fn ($p) => $p->isNot($parent));

            foreach ($others as $other) {
                // Only log if the parent is Auditable
                if (! method_exists($parent, 'isAuditingEnabled')) {
                    continue;
                }

                // Only log if the relation is explicitly listed in the parent's track_relations config.
                // This prevents duplicate inverse logs (e.g., logging "crossDockOutgoings removed" on Contact
                // when the intended log is "contacts removed" on CrossDockOutgoing).
                $trackedRelations = method_exists($parent, 'getAuditConfig')
                    ? ($parent->getAuditConfig()['track_relations'] ?? [])
                    : [];

                // Guess relation name on $parent for $other — try both the related model name
                // and the pivot class name (for polymorphic pivots like OuterPackingMaterial)
                $relationName = Str::plural(Str::camel(class_basename($other)));
                if (! in_array($relationName, $trackedRelations)) {
                    $relationName = Str::plural(Str::camel(class_basename($pivot)));
                }

                if (! in_array($relationName, $trackedRelations)) {
                    continue;
                }

                // Prepare added/removed arrays
                $addedData = [];
                if ($event === 'created') {
                    $addedData[] = $this->formatRelationData($other);
                }

                $removedData = [];
                if ($event === 'deleted') {
                    $removedData[] = $this->formatRelationData($other);
                }

                // Register with PendingAudit
                PendingAudit::getInstance()->registerChange(
                    $parent,
                    AuditAction::UPDATED,
                    [], // No attribute changes on parent
                    [
                        $relationName => [
                            'added' => $addedData,
                            'removed' => $removedData,
                        ],
                    ],
                );
            }
        }
    }

    /**
     * Handle pivot attached event (avoiding duplicates if Pivot model exists)
     */
    public function pivotAttached($model, $relationName, $pivotIds, $pivotAttributes)
    {
        // Standard attach with 'using' fires 'created' on Pivot model, which we already handle.
    }

    /**
     * Handle pivot detached event (Crucial for detaching)
     */
    public function pivotDetached($model, $relationName, $pivotIds)
    {
        if (empty($pivotIds)) {
            return;
        }

        try {
            $relation = $model->$relationName();
            $relatedModel = $relation->getRelated();

            // Fetch related items
            $relatedItems = $relatedModel::whereIn($relatedModel->getKeyName(), $pivotIds)->get();

            $removedData = $relatedItems->map(function ($item) {
                return $this->formatRelationData($item);
            })->toArray();

            if (empty($removedData)) {
                return;
            }

            // Register with PendingAudit
            PendingAudit::getInstance()->registerChange(
                $model,
                AuditAction::RELATIONS_UPDATED,
                [],
                [
                    $relationName => [
                        'added' => [],
                        'removed' => $removedData,
                    ],
                ],
            );

        } catch (\Exception $e) {
            Log::error('AuditObserver: pivotDetached failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Handle pivot updated event
     */
    public function pivotUpdated($model, $relationName, $pivotIds, $pivotAttributes)
    {
        // Similar to attached, might duplicate 'updated' on Pivot model.
    }

    /**
     * Handle logging parent relations on create/delete
     */
    protected function handleParentLogging(Model $model, string $event): void
    {
        if (! method_exists($model, 'getAuditParents')) {
            return;
        }

        $parents = $model->getAuditParents();
        if (empty($parents)) {
            return;
        }

        foreach ($parents as $relationName) {
            try {
                if (! method_exists($model, $relationName)) {
                    continue;
                }

                $relation = $model->$relationName();
                $parent = $relation->first(); // Get the parent model instance

                if (! $parent || ! ($parent instanceof Model)) {
                    continue;
                }

                // Check if parent is auditable
                if (! method_exists($parent, 'isAuditingEnabled')) {
                    continue;
                }

                // Prepare changes
                $childData = $this->formatRelationData($model);

                $added = [];
                $removed = [];

                if ($event === 'created') {
                    $added[] = $childData;
                } elseif ($event === 'deleted') {
                    $removed[] = $childData;
                }

                // Guess the inverse relation name (from Parent perspective)
                // e.g. Child is StoragePosition, Parent is Warehouse
                // Relation on Child is "warehouse"
                // Relation on Parent should be "storage_positions"
                // We can guess it from child class name pluralized?
                $inverseRelation = Str::plural(Str::camel(class_basename($model)));

                PendingAudit::getInstance()->registerChange(
                    $parent,
                    AuditAction::RELATIONS_UPDATED,
                    [],
                    [
                        $inverseRelation => [
                            'added' => $added,
                            'removed' => $removed,
                        ],
                    ],
                );

            } catch (\Exception $e) {
                // Ignore errors to avoid blocking main execution
            }
        }
    }

    /**
     * Check if should audit this model
     */
    protected function shouldAudit(Model $model): bool
    {
        if (! in_array(Auditable::class, class_uses_recursive($model))) {
            return false;
        }

        return $model::isAuditingEnabled();
    }

    /**
     * Format relation data to be minimal (id, name, type)
     */
    private function formatRelationData(Model $model): array
    {
        return [
            'id' => $model->getKey(),
            'name' => $model->name ?? $model->title ?? $model->label ?? $model->code ?? ('#'.$model->getKey()),
            'type' => get_class($model),
        ];
    }
}
