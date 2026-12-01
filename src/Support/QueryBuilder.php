<?php

namespace Scholar\AiQuery\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Turns a validated query spec into a real Eloquent query. This is the
 * replacement for "wrap LLM-generated PHP in a closure and eval it" — every
 * method called here is one you wrote and can unit-test, not something the
 * model produced.
 */
final class QueryBuilder
{
    public function build(array $spec, QueryableDefinition $definition): Builder
    {
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
        $modelClass = $definition->modelClass;
        $query = $modelClass::query();

        // Only ever select known-safe columns, so nothing unregistered can
        // leak through even if the model has other columns.
        $keyName = (new $modelClass)->getKeyName();
        $query->select(array_values(array_unique([$keyName, ...$definition->allowedColumns()])));

        foreach ($spec['filters'] ?? [] as $filter) {
            $this->applyFilter($query, $filter);
        }

        $filteredRelations = [];
        foreach ($this->mergeRelationFilters($spec['relation_filters'] ?? []) as $relationFilter) {
            $filteredRelations[] = $relationFilter['relation'];
            $this->applyRelationFilter($query, $relationFilter, $definition);
        }

        // For list queries, eager-load any remaining allowed relations so
        // related names/titles are included instead of only foreign key IDs.
        if (($spec['aggregate'] ?? 'list') === 'list') {
            $model = $query->getModel();
            foreach ($definition->allowedRelations() as $relationName => $columns) {
                if (in_array($relationName, $filteredRelations, true)) {
                    continue;
                }
                if (! method_exists($model, $relationName)) {
                    continue;
                }
                $this->eagerLoadRelation($query, $relationName, $columns);
            }
        }

        // Applied last on purpose: nothing above this line can override it.
        if ($scope = $definition->getScope()) {
            $scope($query);
        }

        return $query;
    }

    /**
     * BUG FIX: if the LLM emits two relation_filters entries for the same
     * relation (e.g. one for "status = unpaid" and another for
     * "amount > 100" on feePayments), applying them independently is wrong
     * two ways: (1) two separate whereHas() calls become two independent
     * EXISTS subqueries — "some payment is unpaid" AND "some payment is
     * >100" — which can each be satisfied by a *different* row, not
     * necessarily one row matching both; and (2) two separate with()
     * calls for the same relation key silently overwrite each other in
     * Eloquent's eager-load array, so the first constraint's columns are
     * lost entirely. Merging first means one EXISTS subquery and one
     * with() call, with all filters correctly ANDed together.
     *
     * @param array<int, array{relation: string, filters?: array}> $relationFilters
     * @return array<int, array{relation: string, filters: array}>
     */
    private function mergeRelationFilters(array $relationFilters): array
    {
        $merged = [];

        foreach ($relationFilters as $relationFilter) {
            $name = $relationFilter['relation'];
            $merged[$name]['relation'] = $name;
            $merged[$name]['filters'] = array_merge(
                $merged[$name]['filters'] ?? [],
                $relationFilter['filters'] ?? []
            );
        }

        return array_values($merged);
    }

    private function applyRelationFilter(Builder $query, array $relationFilter, QueryableDefinition $definition): void
    {
        $relationName = $relationFilter['relation'];
        $columns = $definition->relationColumns($relationName) ?? [];

        $constraint = function (Builder $q) use ($relationFilter): void {
            foreach ($relationFilter['filters'] ?? [] as $filter) {
                $this->applyFilter($q, $filter);
            }
        };

        // whereHas constrains the parent query.
        $query->whereHas($relationName, $constraint);

        $this->eagerLoadRelation($query, $relationName, $columns, $constraint);
    }

    private function eagerLoadRelation(Builder $query, string $relationName, array $columns, ?\Closure $constraint = null): void
    {
        if ($columns === []) {
            if ($constraint !== null) {
                $query->with([$relationName => fn (Relation $q) => $q->where($constraint)]);
            } else {
                $query->with($relationName);
            }

            return;
        }

        $relationInstance = $query->getModel()->{$relationName}();

        if (! $this->hasKnownKeyColumns($relationInstance)) {
            if ($constraint !== null) {
                $query->with([$relationName => fn (Relation $q) => $q->where($constraint)]);
            } else {
                $query->with($relationName);
            }

            return;
        }

        $keyColumns = $this->relationKeyColumns($relationInstance);

        $query->with([$relationName => function (Relation $q) use ($constraint, $columns, $keyColumns): void {
            if ($constraint !== null) {
                $q->where($constraint);
            }
            $q->select(array_values(array_unique([...$keyColumns, ...$columns])));
        }]);
    }

    /** Whether relationKeyColumns() below has a verified answer for this relation type. */
    private function hasKnownKeyColumns(Relation $relation): bool
    {
        return $relation instanceof HasOneOrMany
            || $relation instanceof BelongsTo
            || $relation instanceof BelongsToMany;
    }

    /** Columns Eloquent needs present (beyond the ones the caller asked for) to hydrate this relation correctly. */
    private function relationKeyColumns(Relation $relation): array
    {
        $columns = [$relation->getRelated()->getKeyName()];

        if ($relation instanceof HasOneOrMany) {
            $columns[] = $relation->getForeignKeyName();
        } elseif ($relation instanceof BelongsTo) {
            $columns[] = $relation->getOwnerKeyName();
        } elseif ($relation instanceof BelongsToMany) {
            // Pivot keys are attached by Eloquent itself via the pivot
            // relation; nothing extra needs to be selected here.
        }

        return array_values(array_unique($columns));
    }

    private function applyFilter(Builder $query, array $filter): void
    {
        $field = $filter['field'];
        $value = $filter['value'];

        match ($filter['operator']) {
            'in' => $query->whereIn($field, $this->toArray($value)),
            'between' => $query->whereBetween($field, $this->toArray($value)),
            'like' => $query->where($field, 'like', "%{$value}%"),
            default => $query->where($field, $filter['operator'], $value),
        };
    }

    private function toArray(mixed $value): array
    {
        return is_array($value) ? $value : array_map('trim', explode(',', (string) $value));
    }
}
