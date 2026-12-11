<?php

namespace DeltaWhyDev\AuditLog\Services\Audit;

use DeltaWhyDev\AuditLog\Enums\AuditAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PendingAudit
{
    /**
     * Singleton instance
     */
    protected static ?self $instance = null;

    /**
     * Pending changes keyed by model class and ID
     * @var array<string, array>
     */
    protected array $pending = [];

    /**
     * Get singleton instance
     */
    public static function getInstance(): self
    {
        if (static::$instance === null) {
            static::$instance = new self();
        }
        return static::$instance;
    }

    /**
     * Register a change for a model
     */
    public function registerChange(Model $model, AuditAction $action, array $attributes = [], array $relations = [], array $metadata = []): void
    {
        $key = $this->getKey($model);

        // A record created and deleted before the flush keeps its Created entry with the values:
        // it is written first, then the Deleted entry with the last values.
        if ($action === AuditAction::DELETED && ($this->pending[$key]['action'] ?? null) === AuditAction::CREATED) {
            $created = $this->pending[$key];
            $this->pending[$key] = [
                'model' => $model,
                'action' => AuditAction::DELETED,
                'attributes' => [],
                'relations' => [],
                'metadata' => [],
                'transactionLevel' => $created['transactionLevel'],
                'preceding' => $created,
            ];
        }

        $isNew = !isset($this->pending[$key]);

        if ($isNew) {
            $this->pending[$key] = [
                'model' => $model,
                'action' => $action,
                'attributes' => [],
                'relations' => [],
                'metadata' => [],
                'transactionLevel' => DB::transactionLevel(),
            ];
        }

        // Always merge action, attributes and relations before flushing
        $currentAction = $this->pending[$key]['action'];
        if ($action === AuditAction::DELETED) {
             $this->pending[$key]['action'] = AuditAction::DELETED;
        } elseif ($currentAction !== AuditAction::CREATED && $currentAction !== AuditAction::DELETED) {
             if ($action === AuditAction::CREATED) {
                 $this->pending[$key]['action'] = AuditAction::CREATED;
             }
        }

        // Metadata of the writer that knows the context (e.g. the stage of a completion) is kept for the merged entry.
        $this->pending[$key]['metadata'] = array_merge($this->pending[$key]['metadata'], $metadata);

        foreach ($attributes as $field => $change) {
            if (!isset($this->pending[$key]['attributes'][$field])) {
                $this->pending[$key]['attributes'][$field] = $change;
            } else {
                $this->pending[$key]['attributes'][$field]['new'] = $change['new'];
            }
        }

        foreach ($relations as $relationName => $changes) {
            if (!isset($this->pending[$key]['relations'][$relationName])) {
                $this->pending[$key]['relations'][$relationName] = [
                    'added' => [],
                    'removed' => [],
                ];
            }

            if (!empty($changes['added'])) {
                $this->pending[$key]['relations'][$relationName]['added'] = array_merge(
                    $this->pending[$key]['relations'][$relationName]['added'],
                    $changes['added']
                );
            }

            if (!empty($changes['removed'])) {
                $this->pending[$key]['relations'][$relationName]['removed'] = array_merge(
                    $this->pending[$key]['relations'][$relationName]['removed'],
                    $changes['removed']
                );
            }
        }

        // Schedule flush only once per key
        if ($isNew) {
            if (DB::transactionLevel() > 0) {
                DB::afterCommit(function () use ($key) {
                    $this->flush($key);
                });
            }
            // Non-transactional changes are flushed by the terminating callback
            // registered in AuditLogServiceProvider::boot(). This allows sync()
            // operations (which fire separate detach/attach events) to merge
            // into a single audit log entry.
        }
    }

    /**
     * Forget the changes registered inside a transaction that was rolled back: their rows are gone,
     * so the terminating flush must not log them.
     */
    public function discardRolledBack(int $transactionLevel): void
    {
        foreach ($this->pending as $key => $data) {
            if ($data['transactionLevel'] > $transactionLevel) {
                unset($this->pending[$key]);
            }
        }
    }

    /**
     * Flush all pending changes
     */
    public function flushAll(): void
    {
        foreach (array_keys($this->pending) as $key) {
            $this->flush($key);
        }
    }

    /**
     * Flush pending changes for a specific key
     */
    protected function flush(string $key): void
    {
        if (!isset($this->pending[$key])) {
            return;
        }

        $data = $this->pending[$key];
        unset($this->pending[$key]); // Clear ensuring we don't double log if called again

        if (isset($data['preceding'])) {
            $this->write($data['preceding']);
        }

        $this->write($data);
    }

    /**
     * Write the audit log entry of one pending change
     */
    protected function write(array $data): void
    {
        $model = $data['model'];
        $action = $data['action'];
        $attributes = $data['attributes'];
        $relations = $data['relations'];

        // If no changes at all, skip
        if (empty($attributes) && empty($relations) && $action !== AuditAction::DELETED && $action !== AuditAction::RESTORED && $action !== AuditAction::CREATED) {
            return;
        }

        // If action is RELATIONS_UPDATED but we have attribute changes, upgrade to UPDATED
        if ($action === AuditAction::RELATIONS_UPDATED && !empty($attributes)) {
            $action = AuditAction::UPDATED;
        }

        // Write the log using AuditLogger builder
        $builder = AuditLogger::for($model)
            ->action($action)
            ->by(AuditLogger::resolveActor());

        if (!empty($data['metadata'])) {
            $builder->metadata($data['metadata']);
        }

        $this->writeLogViaBuilder($builder, $attributes, $relations);
    }

    protected function writeLogViaBuilder($builder, $attributes, $relations)
    {
        if (!empty($attributes)) {
            $builder->withRawAttributes($attributes);
        }
        
        foreach ($relations as $name => $changes) {
            $builder->withRelations($name, $changes['added'], $changes['removed']);
        }
        
        // We can pass empty metadata as default handling in builder adds request_id etc.
        $builder->log();
    }

    protected function getKey(Model $model): string
    {
        return get_class($model) . ':' . $model->getKey();
    }
}
