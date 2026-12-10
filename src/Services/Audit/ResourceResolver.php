<?php

namespace DeltaWhyDev\AuditLog\Services\Audit;

use Illuminate\Support\Str;
use Laravel\Nova\Nova;
use Laravel\Nova\Resource;

class ResourceResolver
{
    /**
     * Cache for resolved actors to prevent N+1 queries
     */
    protected static array $resolvedActors = [];

    /**
     * Cache for resolved entities to prevent N+1 queries
     */
    protected static array $resolvedEntities = [];

    /**
     * Resolve a Model to a short entity_type alias for storage.
     * Checks the package entity_type_map first, then falls back to getMorphClass().
     */
    public static function resolveEntityType(\Illuminate\Database\Eloquent\Model $entity): string
    {
        $map = config('audit-log.entity_type_map', []);

        if (! empty($map)) {
            $fqcn = get_class($entity);

            $alias = array_search($fqcn, $map);
            if ($alias !== false) {
                return $alias;
            }
        }

        return $entity->getMorphClass();
    }

    /**
     * Resolve an entity_type alias back to a FQCN.
     * Checks the package entity_type_map first, then Laravel's global morphMap,
     * then treats the value as a FQCN directly.
     */
    public static function resolveEntityClass(string $entityType): string
    {
        // 1. Check package entity_type_map (alias => FQCN)
        $map = config('audit-log.entity_type_map', []);

        if (isset($map[$entityType])) {
            return $map[$entityType];
        }

        // 2. Check Laravel's global morphMap
        $morphed = \Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($entityType);

        if ($morphed) {
            return $morphed;
        }

        // 3. Treat as FQCN
        return $entityType;
    }

    /**
     * All config-lookup keys that may represent a stored entity_type, in priority order:
     * the value exactly as stored, its resolved FQCN, and its registered morph alias.
     *
     * This lets per-entity config (transformers, hidden_fields, ...) be keyed by either
     * the morph alias or the model FQCN, and still resolve regardless of which form a
     * given record happened to store — records written before a model joined the
     * entity_type_map keep the FQCN, later ones store the alias.
     *
     * @return array<int, string>
     */
    public static function entityTypeCandidates(string $entityType): array
    {
        $map = config('audit-log.entity_type_map', []);
        $fqcn = self::resolveEntityClass($entityType);
        $alias = array_search($fqcn, $map, true);

        return array_values(array_unique(array_filter(
            [$entityType, $fqcn, $alias !== false ? $alias : null],
            static fn ($candidate) => is_string($candidate) && $candidate !== '',
        )));
    }

    /**
     * Fields of an entity hidden from the audit log display (config audit-log.hidden_fields),
     * keyed there by either the morph alias or the FQCN.
     *
     * @return array<int, string>
     */
    public static function hiddenFields(string $entityType): array
    {
        $hiddenFields = [];
        foreach (self::entityTypeCandidates($entityType) as $candidate) {
            $hiddenFields = array_merge($hiddenFields, config("audit-log.hidden_fields.{$candidate}", []));
        }

        return $hiddenFields;
    }

    /**
     * Fields to name an entity by, in order of preference: the one configured for its type
     * (config audit-log.display_fields, keyed by either the alias or the FQCN), then the common ones.
     *
     * @param  array<int, string>  $commonFields
     * @return array<int, string>
     */
    public static function nameFields(string $entityType, array $commonFields): array
    {
        $displayFields = config('audit-log.display_fields', []);

        foreach (self::entityTypeCandidates($entityType) as $candidate) {
            if (! empty($displayFields[$candidate])) {
                return [$displayFields[$candidate], ...$commonFields];
            }
        }

        return $commonFields;
    }

    /**
     * Get the configured User model class name.
     */
    public static function getUserModel(): string
    {
        return config('audit-log.actor.user_model') ?? config('auth.providers.users.model') ?? 'App\\Models\\User';
    }

    /**
     * Get human-readable display name for an actor.
     */
    public static function getActorDisplayName(string|int|null $actorId): string
    {
        if (! $actorId) {
            return 'System';
        }

        $cacheKey = 'user_'.$actorId;
        if (isset(self::$resolvedActors[$cacheKey])) {
            return self::$resolvedActors[$cacheKey];
        }

        $userModel = self::getUserModel();

        if (class_exists($userModel)) {
            $user = self::findEntity($userModel, $actorId);

            if ($user) {
                $deletedMark = method_exists($user, 'trashed') && $user->trashed() ? ' (deleted)' : '';

                // Try to find a display name from common fields
                $nameFields = ['name', 'fullname', 'full_name', 'username', 'email'];
                foreach ($nameFields as $field) {
                    if (! empty($user->$field)) {
                        return self::$resolvedActors[$cacheKey] = $user->$field.$deletedMark;
                    }
                }

                return self::$resolvedActors[$cacheKey] = "User #{$actorId}".$deletedMark;
            }
        }

        return self::$resolvedActors[$cacheKey] = "User #{$actorId}";
    }

    /**
     * Find an entity, a soft-deleted one included: its name stays readable in its own logs.
     * withTrashed() is a scope of the query, not a method of the model.
     */
    public static function findEntity(string $entityClass, string|int $entityId): ?\Illuminate\Database\Eloquent\Model
    {
        $query = $entityClass::query();

        if (self::usesSoftDeletes($entityClass)) {
            $query->withTrashed();
        }

        return $query->find($entityId);
    }

    public static function usesSoftDeletes(string $class): bool
    {
        return in_array(\Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive($class), true);
    }

    /**
     * Get human-readable display name for an entity.
     */
    public static function getEntityDisplayName(string $entityType, string|int $entityId): string
    {
        $cacheKey = $entityType.'_'.$entityId;
        if (isset(self::$resolvedEntities[$cacheKey])) {
            return self::$resolvedEntities[$cacheKey];
        }

        try {
            $entityClass = self::resolveEntityClass($entityType);
            if (! class_exists($entityClass)) {
                return self::$resolvedEntities[$cacheKey] = "#{$entityId}";
            }

            $entity = self::findEntity($entityClass, $entityId);

            if (! $entity) {
                return self::$resolvedEntities[$cacheKey] = "#{$entityId} (deleted)";
            }

            $deletedMark = method_exists($entity, 'trashed') && $entity->trashed() ? ' (deleted)' : '';

            // Try the configured field, then common name fields in order of preference
            $nameFields = self::nameFields($entityType, ['name', 'title', 'label', 'code', 'reference', 'ref', 'email', 'identifier', 'fullname', 'full_name', 'username']);

            foreach ($nameFields as $field) {
                if (isset($entity->{$field}) && ! empty($entity->{$field})) {
                    $value = $entity->{$field};
                    // Truncate long names
                    if (is_string($value) && strlen($value) > 50) {
                        return self::$resolvedEntities[$cacheKey] = mb_strcut($value, 0, 47).'...'.$deletedMark;
                    }

                    return self::$resolvedEntities[$cacheKey] = (string) $value.$deletedMark;
                }
            }

            // Fall back to ID
            return self::$resolvedEntities[$cacheKey] = "#{$entityId}".$deletedMark;
        } catch (\Throwable $e) {
            return self::$resolvedEntities[$cacheKey] = "#{$entityId}";
        }
    }

    /**
     * Get Nova resource URI for an entity.
     */
    public static function getNovaResourceUri(string $entityType, string|int $entityId): ?string
    {
        $entityClass = self::resolveEntityClass($entityType);

        // 1. Try common mapping patterns based on config
        $modelBasename = class_basename($entityClass);
        $novaNamespace = config('audit-log.nova.namespace', 'App\\Nova');

        $possibleResourceClass = $novaNamespace.'\\'.$modelBasename;
        if (class_exists($possibleResourceClass) && is_subclass_of($possibleResourceClass, Resource::class)) {
            return '/nova/resources/'.$possibleResourceClass::uriKey().'/'.$entityId;
        }

        // 2. Try to find by checking registered resources (slower but more accurate)
        if (class_exists(Nova::class)) {
            try {
                foreach (Nova::$resources as $resource) {
                    if (is_subclass_of($resource, Resource::class)) {
                        $resourceModel = $resource::$model ?? null;
                        if ($resourceModel === $entityClass || $resourceModel === $entityType) {
                            return '/nova/resources/'.$resource::uriKey().'/'.$entityId;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Silently fail
            }
        }

        return null;
    }

    /**
     * Guess related model class from relation name.
     */
    public static function guessRelatedModelClass(string $relation): ?string
    {
        $singular = Str::singular($relation);
        $studly = Str::studly($singular);
        $modelNamespace = config('audit-log.model_namespace', 'App\\Models');

        // Configurable candidates
        $candidates = [
            "{$modelNamespace}\\{$studly}",
            "{$modelNamespace}\\{$studly}\\{$studly}", // Nested folder structure support
            "{$modelNamespace}\\User\\{$studly}",      // Project specific legacy support
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
