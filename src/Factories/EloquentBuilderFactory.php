<?php

namespace Comhon\EntityRequester\Factories;

use BackedEnum;
use Carbon\Carbon;
use Comhon\EntityRequester\Database\RelationJoiner;
use Comhon\EntityRequester\Database\Utils;
use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\EntityRequest\Importer;
use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\ModelResolverContract\ModelResolverInterface;
use DateTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * @phpstan-import-type SortElement from EntityRequest
 */
class EloquentBuilderFactory
{
    public function __construct(
        private ModelResolverInterface $modelResolver,
        private Importer $importer,
    ) {}

    /**
     * transform given inputs to query builder
     *
     * @param  array<string, mixed>  $inputs  raw entity request inputs
     * @return Builder<Model>
     */
    public function fromInputs(array $inputs, ?string $modelClass = null): Builder
    {
        return $this->fromEntityRequest($this->importer->import($inputs, $modelClass));
    }

    /**
     * transform given entity request to query builder
     *
     * @return Builder<Model>
     */
    public function fromEntityRequest(EntityRequest $entityRequest): Builder
    {
        $class = $entityRequest->getModelClass();

        /** @var Builder<Model> $query */
        $query = $class::query();
        $this->addSort($query, $entityRequest->getSort());

        if ($entityRequest->getFilter()) {
            $this->addFilter($query, $entityRequest->getFilter());
        }

        return $query;
    }

    /**
     * @param  Builder<*>|JoinClause  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     * @return Builder<*>|JoinClause
     */
    private function addFilter(
        Builder|JoinClause $query,
        AbstractCondition $filter,
        bool $and = true,
        ?string $table = null,
        ?string $jsonPathPrefix = null,
    ): Builder|JoinClause {
        match (get_class($filter)) {
            Condition::class => $this->addCondition($query, $filter, $and, $table, $jsonPathPrefix),
            Group::class => $this->addGroup($query, $filter, $and, $table, $jsonPathPrefix),
            EntityCondition::class => $this->addEntityCondition($this->requireBuilder($query, $filter), $filter, $and, $table, $jsonPathPrefix),
            MorphCondition::class => $this->addMorphEntityCondition($this->requireBuilder($query, $filter), $filter, $and),
            Scope::class => $jsonPathPrefix !== null
                ? throw new \Exception('Scopes are not supported inside non-relationship entity conditions')
                : $this->addScope($this->requireBuilder($query, $filter), $filter, $and),
            default => throw new InvalidArgumentException('Unsupported condition class '.get_class($filter)),
        };

        return $query;
    }

    /**
     * @param  Builder<*>|JoinClause  $query
     * @return Builder<*>
     */
    private function requireBuilder(Builder|JoinClause $query, AbstractCondition $filter): Builder
    {
        return $query instanceof Builder
            ? $query
            : throw new \LogicException(get_class($filter).' is not supported on join clauses');
    }

    /**
     * @param  Builder<*>|JoinClause  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     */
    private function addCondition(
        Builder|JoinClause $query,
        Condition $condition,
        bool $and = true,
        ?string $table = null,
        ?string $jsonPathPrefix = null,
    ): void {
        $propertyId = $condition->getProperty();

        if (empty($table)) {
            if ($query instanceof JoinClause) {
                if (! is_string($query->table)) {
                    throw new \LogicException('conditions are not supported on join clauses with expression table');
                }
                $table = str_contains($query->table, ' as ') ? explode(' as ', $query->table)[1] : $query->table;
            } else {
                $table = $query->getModel()->getTable();
            }
        }

        $value = $condition->getValue();
        $operator = $condition->getOperator();

        $column = $jsonPathPrefix
            ? "$table.{$jsonPathPrefix}->{$propertyId}"
            : "$table.{$propertyId}";
        $connector = $and ? 'and' : 'or';

        match ($operator) {
            ConditionOperator::In => $query->whereIn($column, $value, $connector),
            ConditionOperator::NotIn => $query->whereNotIn($column, $value, $connector),
            ConditionOperator::Contains => $query->whereJsonContains($column, $value, $connector),
            ConditionOperator::NotContains => $query->whereJsonDoesntContain($column, $value, $connector),
            ConditionOperator::HasKey => $query->whereJsonContainsKey($column.'->'.$value, $connector),
            ConditionOperator::HasNotKey => $query->whereJsonDoesntContainKey($column.'->'.$value, $connector),
            ConditionOperator::NotLike => $query->where($column, 'not like', $value, $connector),
            ConditionOperator::NotIlike => $query->where($column, 'not ilike', $value, $connector),
            default => $query->where($column, $operator->value, $value, $connector),
        };
    }

    /**
     * @param  Builder<*>|JoinClause  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     */
    private function addGroup(
        Builder|JoinClause $query,
        Group $group,
        bool $and,
        ?string $table = null,
        ?string $jsonPathPrefix = null,
    ): void {
        $function = function ($subQuery) use ($group, $table, $jsonPathPrefix) {
            foreach ($group->getConditions() as $condition) {
                $this->addFilter($subQuery, $condition, $group->getOperator() == GroupOperator::And, $table, $jsonPathPrefix);
            }
        };
        if ($and) {
            $query->where($function);
        } else {
            $query->orWhere($function);
        }
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addEntityCondition(
        Builder $query,
        EntityCondition $condition,
        bool $and,
        ?string $table,
        ?string $jsonPathPrefix = null,
    ): void {
        $propertyId = $condition->getProperty();
        $model = $query->getModel();
        $isRelation = method_exists($model, $propertyId) && $model->$propertyId() instanceof Relation;

        if ($isRelation) {
            $this->addRelationshipEntityCondition($query, $condition, $and, $table);
        } else {
            $this->addJsonCondition($query, $condition, $and, $table, $jsonPathPrefix);
        }
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addRelationshipEntityCondition(
        Builder $query,
        EntityCondition $condition,
        bool $and,
        ?string $table,
    ): void {
        $propertyId = $condition->getProperty();
        $filter = $condition->getFilter();
        $isHas = $condition->getOperator() == EntityConditionOperator::Has;
        $countOperator = $condition->getCountOperator()->value ?? '>=';
        $count = $condition->getCount() ?? 1;

        $callback = $filter
            ? function ($subquery) use ($filter, $table) {
                if ($table) {
                    $first = explode('.', $subquery->getQuery()->wheres[0]['first']);
                    $subquery->getQuery()->wheres[0]['first'] = $table.".{$first[1]}";
                }
                $this->addFilter($subquery, $filter);
            }
        : null;

        $boolean = $and ? 'and' : 'or';
        $isHas
            ? $query->has($propertyId, $countOperator, $count, $boolean, $callback)
            : $query->doesntHave($propertyId, $boolean, $callback);
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addJsonCondition(
        Builder $query,
        EntityCondition $condition,
        bool $and,
        ?string $table,
        ?string $jsonPathPrefix = null,
    ): void {
        $propertyId = $condition->getProperty();
        $filter = $condition->getFilter();
        $isHas = $condition->getOperator() === EntityConditionOperator::Has;

        if (! $isHas && $filter) {
            throw new \Exception("Operator 'has_not' with filter is not supported on non-relationship property '$propertyId'");
        }
        if ($condition->getCountOperator() !== null || $condition->getCount() !== null) {
            throw new \Exception("Options 'count_operator' and 'count' are not supported on non-relationship property '$propertyId'");
        }

        if (empty($table)) {
            $table = $query->getModel()->getTable();
        }

        $columnPath = $jsonPathPrefix
            ? "{$jsonPathPrefix}->{$propertyId}"
            : $propertyId;

        if (! $filter) {
            $column = "$table.{$columnPath}";
            if ($isHas) {
                $and ? $query->whereNotNull($column) : $query->orWhereNotNull($column);
            } else {
                $and ? $query->whereNull($column) : $query->orWhereNull($column);
            }

            return;
        }

        $this->addFilter($query, $filter, $and, $table, $columnPath);
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addMorphEntityCondition(
        Builder $query,
        MorphCondition $condition,
        bool $and,
    ): void {
        $propertyId = $condition->getProperty();
        $filter = $condition->getFilter();
        $isHas = $condition->getOperator() == EntityConditionOperator::Has;
        $countOperator = $condition->getCountOperator()->value ?? '>=';
        $count = $condition->getCount() ?? 1;

        $entityClasses = array_map(
            fn ($name) => $this->modelResolver->getClass($name)
                ?? throw new \Exception("Entity '$name' is not a valid entity name"),
            $condition->getEntities()
        );

        $callback = $filter
            ? function ($subquery, $type) use ($filter) {
                $this->addFilter($subquery, $filter);
            }
        : null;

        $boolean = $and ? 'and' : 'or';
        $isHas
            ? $query->hasMorph($propertyId, $entityClasses, $countOperator, $count, $boolean, $callback)
            : $query->doesntHaveMorph($propertyId, $entityClasses, $boolean, $callback);
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addScope(Builder $query, Scope $scope, bool $and): void
    {
        $scopeName = $scope->getName();
        $scopeParameters = $this->castScopeParameters($query->getModel(), $scopeName, $scope->getParameters() ?? []);

        $callWhere = $and ? 'where' : 'orWhere';
        $query->$callWhere(function ($subquery) use ($scopeName, $scopeParameters) {
            $subquery->$scopeName(...$scopeParameters);
        });
    }

    /**
     * @param  list<mixed>  $parameters
     * @return list<mixed>
     */
    private function castScopeParameters(Model $model, string $scopeName, array $parameters): array
    {
        $scopeMethod = 'scope'.ucfirst($scopeName);
        if (! method_exists($model, $scopeMethod)) {
            $scopeMethod = $scopeName;
        }

        $reflection = new ReflectionMethod($model, $scopeMethod);
        $methodParameters = $reflection->getParameters();
        array_shift($methodParameters);

        foreach ($methodParameters as $index => $methodParameter) {
            if (! array_key_exists($index, $parameters)) {
                break;
            }
            $type = $methodParameter->getType();
            if (! $type instanceof ReflectionNamedType) {
                continue;
            }
            $typeName = $type->getName();
            if (is_a($typeName, Carbon::class, true) || is_a($typeName, DateTime::class, true)) {
                $parameters[$index] = Carbon::parse($parameters[$index]);
            } elseif (is_a($typeName, BackedEnum::class, true)) {
                $parameters[$index] = $typeName::from($parameters[$index]);
            } elseif (enum_exists($typeName)) {
                throw new \Exception("enum '$typeName' must be backed");
            }
        }

        return $parameters;
    }

    /**
     * @param  Builder<*>  $query
     * @param  ?list<SortElement>  $sort
     */
    private function addSort(Builder $query, ?array $sort = null): void
    {
        $model = $query->getModel();

        if (! empty($sort)) {
            // Multiple to-many sorts with count/sum/avg produce a cartesian product
            // between joined tables, which corrupts aggregation results.
            // min/max are not affected since duplicates don't change their result.
            $hasUnsafeAggregation = false;
            foreach ($sort as $sortElement) {
                $property = $sortElement['property'];

                if (str_contains($property, '.')) {
                    $segments = explode('.', $property);
                    $rootPropertyId = $segments[0];

                    if (method_exists($model, $rootPropertyId) && $model->$rootPropertyId() instanceof Relation) {
                        $isUnsafeAggregation = $this->addRelationshipSort($query, $sortElement);
                        if ($isUnsafeAggregation) {
                            if ($hasUnsafeAggregation) {
                                throw new \Exception("Invalid \"to many\" sort on property '$property', only one sort with a non-deterministic aggregation (count, sum, avg) is allowed");
                            }
                            $hasUnsafeAggregation = true;
                        }
                    } else {
                        $query->orderBy(implode('->', $segments), $sortElement['order']->value);
                    }
                } else {
                    $query->orderBy($property, $sortElement['order']->value);
                }
            }
        } else {
            $query->orderBy($model->getKeyName());
        }
    }

    /**
     * @param  Builder<*>  $query
     * @param  SortElement  $relationshipSort
     */
    private function addRelationshipSort(Builder $query, array $relationshipSort): bool
    {
        $explodedProperty = explode('.', $relationshipSort['property']);
        $parentModel = $query->getModel();
        $joinType = 'left';
        $aliasLeft = null;
        $relation = null;
        $isToOne = true;
        $filter = $relationshipSort['filter'] ?? null;
        $aliasRight = null;

        for ($i = 0; $i < count($explodedProperty) - 1; $i++) {
            $segmentName = $explodedProperty[$i];

            if (! method_exists($parentModel, $segmentName)) {
                break;
            }

            $relation = $parentModel->query()->getRelation($segmentName);
            if ($relation instanceof MorphTo) {
                throw new \Exception('MorphTo relations not managed for sorting');
            }

            $isLastModel = $i == count($explodedProperty) - 2;
            $currentFilter = $isLastModel ? $filter : null;

            if ($isToOne && ! ($relation instanceof HasOne
                || $relation instanceof BelongsTo
                || $relation instanceof HasOneThrough
                || $relation instanceof MorphOne)) {
                $isToOne = false;
            }

            // We don't have control over scopes and relations with conditions,
            // especially when it comes to table aliases and qualified columns.
            // To avoid SQL errors, we use subqueries to isolate conditions
            // that won't be affected by the rest of the query.
            $needSubquery = ($currentFilter && $this->hasFilterClass($currentFilter, Scope::class))
                || count($relation->getQuery()->getQuery()->wheres) > 0;

            $aliasRight = $needSubquery
                ? $this->addJoinSub($query, $relation, $joinType, $aliasLeft, $currentFilter)
                : $this->addJoin($query, $relation, $joinType, $aliasLeft, $currentFilter);

            $parentModel = $relation->getRelated();
            $joinType = 'inner';
            $aliasLeft = $aliasRight;
        }

        if ($aliasRight === null) {
            throw new \Exception("Invalid relationship sort on property '{$relationshipSort['property']}'");
        }

        $sortProperty = implode('->', array_slice($explodedProperty, $i));

        $requestedModel = $query->getModel();
        $query->select($requestedModel->getTable().'.*');

        $qualifiedProperty = "{$aliasRight}.{$sortProperty}";
        $order = $relationshipSort['order']->value;

        if ($isToOne) {
            $query->orderBy($qualifiedProperty, $order);

            return false;
        }

        if (! isset($relationshipSort['aggregation'])) {
            throw new \Exception("Invalid \"to many\" sort on property '{$relationshipSort['property']}', it must have an aggregation function");
        }

        $aggregation = $relationshipSort['aggregation'];
        $qualifiedProperty = DB::getQueryGrammar()->wrap($qualifiedProperty);
        $query->groupBy("{$requestedModel->getTable()}.{$requestedModel->getKeyName()}")
            // @phpstan-ignore argument.type (built from a grammar wrapped column and enum values, no user input)
            ->orderByRaw("{$aggregation->value}({$qualifiedProperty}) {$order}");

        return in_array($aggregation, [AggregationFunction::Count, AggregationFunction::Sum, AggregationFunction::Avg]);
    }

    /**
     * @param  Builder<*>  $query
     * @param  Relation<*, *, *>  $relation
     */
    private function addJoinSub(
        Builder $query,
        Relation $relation,
        string $joinType = 'inner',
        ?string $aliasLeft = null,
        ?AbstractCondition $filter = null,
    ): string {
        $eloquentSubQuery = $relation->getQuery();
        if ($relation instanceof MorphToMany) {
            $morphColumn = $relation->getTable().'.'.$relation->getMorphType();
            $join = $this->getLastJoin($eloquentSubQuery->getQuery());
            $join->where($morphColumn, $relation->getMorphClass());
            $eloquentSubQuery->getQuery()->addBinding($join->getBindings(), 'join');
        } elseif ($relation instanceof MorphOneOrMany) {
            $morphColumn = $relation->getRelated()->getTable().'.'.$relation->getMorphType();
            $eloquentSubQuery->where($morphColumn, $relation->getMorphClass());
        }

        $aliasRight = Utils::generateAlias("sub_{$relation->getRelated()->getTable()}");
        [$leftOn, $rightOnSub] = RelationJoiner::getjoinColumns($relation, $aliasLeft);

        if ($relation instanceof BelongsToMany || $relation instanceof HasOneOrManyThrough) {
            $aliasColumn = Utils::generateAlias(explode('.', $rightOnSub)[1]);
            $eloquentSubQuery->select(
                $relation->getRelated()->getTable().'.*',
                "$rightOnSub as $aliasColumn",
            );
            $rightOn = Utils::qualify($aliasColumn, $aliasRight);
        } else {
            $rightOn = Utils::qualify($rightOnSub, $aliasRight);
        }

        // the filter must be set on the subquery before doing the join
        // otherwise it is not taken in account
        if ($filter) {
            $this->addFilter($eloquentSubQuery, $filter);
        }

        $query->joinSub(
            $eloquentSubQuery,
            $aliasRight,
            function ($join) use ($leftOn, $rightOn) {
                $join->on($leftOn, $rightOn);
            },
            type: $joinType,
        );

        return $aliasRight;
    }

    /**
     * @param  Builder<*>  $query
     * @param  Relation<*, *, *>  $relation
     */
    private function addJoin(
        Builder $query,
        Relation $relation,
        string $joinType = 'inner',
        ?string $aliasLeft = null,
        ?AbstractCondition $filter = null,
    ): string {
        $aliasRight = RelationJoiner::joinRelation($query, $relation, $joinType, $aliasLeft);

        if ($filter) {
            $relatedModel = $relation->getRelated();
            $originalQueryModel = $query->getModel();
            $query->setModel($relatedModel);
            if ($this->hasFilterClass($filter, EntityCondition::class)) {
                $this->addFilter($query, $filter, true, $aliasRight)
                    ->orWhereNull("{$aliasRight}.{$relatedModel->getKeyName()}");
            } else {
                $join = $this->getLastJoin($query->getQuery());
                $this->addFilter($join, $filter, true);
                $query->getQuery()->addBinding($join->getBindings(), 'where');
            }
            $query->setModel($originalQueryModel);
        }

        return $aliasRight;
    }

    private function getLastJoin(QueryBuilder $query): JoinClause
    {
        return empty($query->joins)
            ? throw new \LogicException('query has no join')
            : $query->joins[array_key_last($query->joins)];
    }

    /**
     * @param  class-string<AbstractCondition>  $filterClass
     */
    private function hasFilterClass(?AbstractCondition $filter, string $filterClass): bool
    {
        if ($filter) {
            $stack = [$filter];
            while (! empty($stack)) {
                $element = array_pop($stack);
                if ($element instanceof $filterClass) {
                    return true;
                }
                if ($element instanceof Group) {
                    array_push($stack, ...$element->getConditions());
                }
            }
        }

        return false;
    }
}
