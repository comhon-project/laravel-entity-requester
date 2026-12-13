<?php

namespace Comhon\EntityRequester\Factories;

use BackedEnum;
use Carbon\Carbon;
use Comhon\EntityRequester\Database\Utils;
use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\EntityRequest\Importer;
use Comhon\EntityRequester\EntityRequest\JsonKeyPath;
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
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;
use LogicException;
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
     * @param  Builder<*>  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     * @return Builder<*>
     */
    private function addFilter(
        Builder $query,
        AbstractCondition $filter,
        bool $and = true,
        ?string $table = null,
        ?string $jsonPathPrefix = null,
    ): Builder {
        match (get_class($filter)) {
            Condition::class => $this->addCondition($query, $filter, $and, $table, $jsonPathPrefix),
            Group::class => $this->addGroup($query, $filter, $and, $table, $jsonPathPrefix),
            EntityCondition::class => $this->addEntityCondition($query, $filter, $and, $table, $jsonPathPrefix),
            MorphCondition::class => $jsonPathPrefix !== null
                ? throw new InvalidArgumentException('MorphCondition is not supported inside non-relationship entity conditions')
                : $this->addMorphEntityCondition($query, $filter, $and),
            Scope::class => $jsonPathPrefix !== null
                ? throw new InvalidArgumentException('Scopes are not supported inside non-relationship entity conditions')
                : $this->addScope($query, $filter, $and),
            default => throw new InvalidArgumentException('Unsupported condition class '.get_class($filter)),
        };

        return $query;
    }

    /**
     * @param  Builder<*>  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     */
    private function addCondition(
        Builder $query,
        Condition $condition,
        bool $and = true,
        ?string $table = null,
        ?string $jsonPathPrefix = null,
    ): void {
        $propertyId = $condition->getProperty();

        if (empty($table)) {
            $table = $query->getModel()->getTable();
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
            ConditionOperator::Contains => $this->addJsonContains($query, $column, $value, $connector, false),
            ConditionOperator::NotContains => $this->addJsonContains($query, $column, $value, $connector, true),
            ConditionOperator::HasKey => $query->whereJsonContainsKey($column.'->'.$this->getJsonKeyPath($value, $operator), $connector),
            ConditionOperator::HasNotKey => $query->whereJsonDoesntContainKey($column.'->'.$this->getJsonKeyPath($value, $operator), $connector),
            ConditionOperator::NotLike => $query->where($column, 'not like', $value, $connector),
            ConditionOperator::NotIlike => $query->where($column, 'not ilike', $value, $connector),
            default => $query->where($column, $operator->value, $value, $connector),
        };
    }

    /**
     * @param  Builder<*>  $query
     * @param  string  $table  if specified, column name will be prefixed by given table name
     */
    private function addGroup(
        Builder $query,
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
        // inside a json path, properties are json keys, never relations of the model
        $isRelation = $jsonPathPrefix === null && $this->isRelation($model, $propertyId);

        if ($isRelation) {
            $this->addRelationshipEntityCondition($query, $condition, $and);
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
    ): void {
        $propertyId = $condition->getProperty();
        $filter = $condition->getFilter();
        $isHas = $condition->getOperator() == EntityConditionOperator::Has;
        $countOperator = $condition->getCountOperator()->value ?? '>=';
        $count = $condition->getCount() ?? 1;

        $callback = $filter
            ? function ($subquery) use ($filter) {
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
            throw new InvalidArgumentException("Operator 'has_not' with filter is not supported on non-relationship property '$propertyId'");
        }
        if ($condition->getCountOperator() !== null || $condition->getCount() !== null) {
            throw new InvalidArgumentException("Options 'count_operator' and 'count' are not supported on non-relationship property '$propertyId'");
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
                ?? throw new InvalidArgumentException("Entity '$name' is not a valid entity name"),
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
            if ($parameters[$index] === null) {
                continue;
            }
            if (is_a($typeName, Carbon::class, true) || is_a($typeName, DateTime::class, true)) {
                $parameters[$index] = Carbon::parse($parameters[$index]);
            } elseif (is_a($typeName, BackedEnum::class, true)) {
                $parameters[$index] = $typeName::from($parameters[$index]);
            } elseif (enum_exists($typeName)) {
                throw new LogicException("enum '$typeName' must be backed");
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
            foreach ($sort as $sortElement) {
                $segments = explode('.', $sortElement['property']);

                if ($this->isRelation($model, $segments[0])) {
                    $this->addRelationshipSort($query, $sortElement);
                } elseif (isset($sortElement['filter']) || isset($sortElement['aggregation'])) {
                    throw new InvalidArgumentException("Options 'filter' and 'aggregation' are only supported on sorts through a relationship (property '{$sortElement['property']}')");
                } else {
                    $query->orderBy(implode('->', $segments), $sortElement['order']->value);
                }
            }
        } else {
            $query->orderBy($model->getKeyName());
        }
    }

    /**
     * Sort through a left joined subquery containing the relation chain, aggregated per root key.
     *
     * @param  Builder<*>  $query
     * @param  SortElement  $relationshipSort
     */
    private function addRelationshipSort(Builder $query, array $relationshipSort): void
    {
        $segments = explode('.', $relationshipSort['property']);
        $relations = $this->getSortRelations($query->getModel(), $segments);
        $propertySegments = array_slice($segments, count($relations));
        $hasProperty = ! empty($propertySegments);
        $aggregation = $this->getSortAggregation($relationshipSort, $relations, $hasProperty);

        $filter = $relationshipSort['filter'] ?? null;
        // when the sorted property is inside an object, the filter applies inside this object
        $filterJsonPath = implode('->', array_slice($propertySegments, 0, -1)) ?: null;
        $subQuery = $query->getQuery()->newQuery();
        $lastIndex = count($relations) - 1;
        $rootLeftOn = $sortKey = $valueTable = '';

        // each relation is isolated in a derived table (ambiguous columns, relation order/limit...)
        foreach ($relations as $index => $relation) {
            [$relationQuery, $leftOn, $rightOn] = $this->getRelationSubQuery(
                $relation,
                $index === $lastIndex ? $filter : null,
                $filterJsonPath,
            );
            $alias = Utils::generateAlias('sub_'.Utils::unqualify($relation->getRelated()->getTable()));
            // compiled by hand instead of passing the query to fromSub/joinSub, so the bindings are added back
            [$relationSql, $relationBindings] = $this->compileDerivedTable($subQuery, $relationQuery);

            if ($index === 0) {
                $subQuery->fromSub($relationSql, $alias)->addBinding($relationBindings, 'from');
                $rootLeftOn = $leftOn;
                $sortKey = Utils::qualify($rightOn, $alias);
            } else {
                $subQuery->joinSub($relationSql, $alias, Utils::qualify($leftOn, $valueTable), '=', Utils::qualify($rightOn, $alias))
                    ->addBinding($relationBindings, 'join');
            }
            $valueTable = $alias;
        }

        $valueColumn = $valueTable.'.'.implode('->', $propertySegments);
        $grammar = $query->getQuery()->getGrammar();

        if ($aggregation) {
            $aggregatedValue = $hasProperty ? $grammar->wrap($valueColumn) : '*';
            $subQuery->select("$sortKey as sort_key")
                // @phpstan-ignore argument.type (built from grammar wrapped columns and enum values, no user input)
                ->selectRaw("{$aggregation->value}({$aggregatedValue}) as {$grammar->wrap('sort_value')}")
                ->groupBy($sortKey);
        } else {
            $subQuery->select("$sortKey as sort_key", "$valueColumn as sort_value");
        }

        $sortAlias = Utils::generateAlias('sort');
        $query->leftJoinSub($subQuery, $sortAlias, $rootLeftOn, '=', "$sortAlias.sort_key");
        $query->select(Utils::unqualify($query->getModel()->getTable()).'.*');

        // root models without related models have no row in the subquery, their count is 0
        $sortValue = $grammar->wrap("$sortAlias.sort_value");
        if ($aggregation === AggregationFunction::Count) {
            $sortValue = "coalesce($sortValue, 0)";
        }
        // @phpstan-ignore argument.type (built from grammar wrapped columns and enum values, no user input)
        $query->orderByRaw("$sortValue {$relationshipSort['order']->value}");
    }

    /**
     * Get the relations matching the leading segments of the sorted property.
     *
     * @param  list<string>  $segments
     * @return non-empty-list<Relation<*, *, *>>
     */
    private function getSortRelations(Model $model, array $segments): array
    {
        $relations = [];

        foreach ($segments as $segment) {
            if (! $this->isRelation($model, $segment)) {
                break;
            }
            $relation = $model->query()->getRelation($segment);
            if ($relation instanceof MorphTo) {
                throw new InvalidArgumentException('MorphTo relations not managed for sorting');
            }
            $relations[] = $relation;
            $model = $relation->getRelated();
        }

        return $relations
            ?: throw new InvalidArgumentException("Invalid relationship sort on property '".implode('.', $segments)."'"); // @codeCoverageIgnore
    }

    /**
     * @param  SortElement  $relationshipSort
     * @param  list<Relation<*, *, *>>  $relations
     */
    private function getSortAggregation(array $relationshipSort, array $relations, bool $hasProperty): ?AggregationFunction
    {
        $property = $relationshipSort['property'];
        $aggregation = $relationshipSort['aggregation'] ?? null;

        // a relationship as last segment can only be counted
        if (! $hasProperty) {
            return $aggregation === AggregationFunction::Count
                ? $aggregation
                : throw new InvalidArgumentException("Invalid sort on relationship '$property', only count aggregation is allowed without property");
        }

        foreach ($relations as $relation) {
            $isToOne = $relation instanceof HasOne
                || $relation instanceof BelongsTo
                || $relation instanceof HasOneThrough
                || $relation instanceof MorphOne;

            if (! $isToOne) {
                return $aggregation
                    ?? throw new InvalidArgumentException("Invalid \"to many\" sort on property '$property', it must have an aggregation function");
            }
        }

        if ($aggregation !== null) {
            throw new InvalidArgumentException("Invalid \"to one\" sort on property '$property', aggregation is not supported");
        }

        return null;
    }

    /**
     * Get the relation query (with morph constraints and filter) and its join columns.
     *
     * @param  Relation<*, *, *>  $relation
     * @return array{QueryBuilder, string, string} [query, left join column, right join column]
     */
    private function getRelationSubQuery(Relation $relation, ?AbstractCondition $filter, ?string $filterJsonPath): array
    {
        // an ordered to-one relation (e.g. hasOne()->latest()) may match several rows, keep the first one per parent
        $isToOne = $relation instanceof HasOne || $relation instanceof MorphOne || $relation instanceof HasOneThrough;
        if ($isToOne && ! empty($relation->getQuery()->getQuery()->orders)) {
            $relation->limit(1);
        }
        $relationQuery = $relation->getQuery();
        if ($relation instanceof MorphToMany) {
            $morphColumn = $relation->getTable().'.'.$relation->getMorphType();
            $join = $this->getLastJoin($relationQuery->getQuery());
            $join->where($morphColumn, $relation->getMorphClass());
            $relationQuery->getQuery()->addBinding($join->getBindings(), 'join');
        } elseif ($relation instanceof MorphOneOrMany) {
            $morphColumn = $relation->getRelated()->getTable().'.'.$relation->getMorphType();
            $relationQuery->where($morphColumn, $relation->getMorphClass());
        }

        [$leftOn, $rightOn] = $this->getJoinColumns($relation);

        // the relation query is used as derived table, it must expose the related columns and the join key
        $relatedColumns = Utils::unqualify($relation->getRelated()->getTable()).'.*';
        if ($relation instanceof BelongsToMany || $relation instanceof HasOneOrManyThrough) {
            $segments = explode('.', $rightOn);
            $aliasColumn = Utils::generateAlias(end($segments));
            $relationQuery->select($relatedColumns, "$rightOn as $aliasColumn");
            $rightOn = $aliasColumn;
        } else {
            $relationQuery->select($relatedColumns);
        }

        if ($filter) {
            $this->addFilter($relationQuery, $filter, true, null, $filterJsonPath);
        }

        // with global scopes, an eloquent subquery compiles its SQL and its bindings on two clones, which may misorder bindings
        return [$relationQuery->toBase(), $leftOn, $rightOn];
    }

    /**
     * Compile a relation query by hand to drop the order by that sql server rejects in a subquery.
     *
     * @return array{string, array<mixed>} [sql, bindings]
     */
    private function compileDerivedTable(QueryBuilder $query, QueryBuilder $relationQuery): array
    {
        // a relation in another database of the same server needs a qualified table, like laravel subqueries
        $database = $relationQuery->getConnection()->getDatabaseName();
        $table = $relationQuery->from;
        if ($database && $database !== $query->getConnection()->getDatabaseName() && is_string($table) && ! str_contains($table, '.')) {
            $relationQuery->from("$database.$table");
        }
        // without limit the relation order has no effect on sql server, with a limit it selects the rows and must be kept
        $isLimited = $relationQuery->groupLimit || $relationQuery->limit || $relationQuery->offset
            || $relationQuery->unionLimit || $relationQuery->unionOffset;
        if ($relationQuery->getGrammar() instanceof SqlServerGrammar && ! $isLimited) {
            $relationQuery->reorder();
        }
        $sql = $relationQuery->toSql();
        $bindings = $relationQuery->getBindings();

        // laravel adds a final order by to limited relations for eager loading
        $order = ' order by '.$relationQuery->getGrammar()->wrap('laravel_row');
        if ($relationQuery->groupLimit !== null && str_ends_with($sql, $order)) {
            $sql = substr($sql, 0, -strlen($order));
        }

        return [$sql, $bindings];
    }

    /**
     * @param  Relation<*, *, *>  $relation
     * @return array{string, string} [left join column, right join column]
     */
    private function getJoinColumns(Relation $relation): array
    {
        return match (true) {
            $relation instanceof BelongsTo => [$relation->getQualifiedForeignKeyName(), $relation->getQualifiedOwnerKeyName()],
            $relation instanceof HasOneOrMany => [$relation->getQualifiedParentKeyName(), $relation->getQualifiedForeignKeyName()],
            $relation instanceof BelongsToMany => [$relation->getQualifiedParentKeyName(), $relation->getQualifiedForeignPivotKeyName()],
            $relation instanceof HasOneOrManyThrough => [$relation->getQualifiedLocalKeyName(), $relation->getQualifiedFirstKeyName()],
            default => throw new LogicException('Unsupported relation type '.get_class($relation)), // @codeCoverageIgnore
        };
    }

    private function getJsonKeyPath(mixed $value, ConditionOperator $operator): string
    {
        return JsonKeyPath::isValid($value)
            ? $value
            : throw new LogicException("value of '{$operator->value}' condition must be a json key path");
    }

    /**
     * @param  Builder<*>  $query
     */
    private function addJsonContains(Builder $query, string $column, mixed $value, string $connector, bool $not): void
    {
        $values = is_array($value) ? $value : [$value];
        if (! array_is_list($values) || array_filter($values, fn ($item) => ! is_scalar($item) && ! is_null($item) && ! $item instanceof BackedEnum)) {
            throw new LogicException("value of '".($not ? 'not_contains' : 'contains')."' condition must be a scalar or a list of scalars");
        }

        // laravel encodes values without error checking on other drivers
        $json = json_encode($values, JSON_THROW_ON_ERROR);

        $grammar = $query->getQuery()->getGrammar();
        if ($grammar instanceof SqlServerGrammar) {
            $this->addSqlServerJsonContains($query, $grammar, $column, $json, $connector, $not);
        } elseif ($grammar instanceof SQLiteGrammar) {
            $this->addSqliteJsonContains($query, $column, $json, $connector, $not);
        } elseif ($not) {
            $query->whereJsonDoesntContain($column, $value, $connector);
        } else {
            $query->whereJsonContains($column, $value, $connector);
        }
    }

    /**
     * Laravel sql server grammar supports scalars only and compares values as case insensitive text.
     *
     * @param  Builder<*>  $query
     */
    private function addSqlServerJsonContains(
        Builder $query,
        SqlServerGrammar $grammar,
        string $column,
        string $json,
        string $connector,
        bool $not,
    ): void {
        $segments = explode('->', $column);
        $field = $grammar->wrap(array_shift($segments));
        $jsonPath = '$.'.implode('.', array_map(fn ($segment) => "\"$segment\"", $segments));
        // quotes escaped like laravel json paths, property names are not validated by fromInputs
        $path = $segments ? ', '.$grammar->quoteString(str_replace("'", "''", $jsonPath)) : '';
        $needle = Utils::generateAlias('needle');
        $item = Utils::generateAlias('item');

        // decimals keep large integers exact, floats keep tiny decimals and exponent notation (not castable to decimal)
        $decimal = fn (string $alias) => "try_cast($alias.[value] as decimal(38, 18))";
        $float = fn (string $alias) => "try_cast($alias.[value] as float)";
        $sameNumber = "(({$decimal($item)} = {$decimal($needle)} or {$decimal($item)} is null or {$decimal($needle)} is null)"
            ." and {$float($item)} = {$float($needle)})";

        // strings and booleans compared byte by byte, binary equality ignores trailing zero bytes
        $sameText = "cast($item.[value] as varbinary(max)) = cast($needle.[value] as varbinary(max))"
            ." and datalength($item.[value]) = datalength($needle.[value])";

        $sameValue = "$item.[type] = $needle.[type] and ($item.[type] = 0"
            ." or ($item.[type] = 2 and $sameNumber) or ($item.[type] in (1, 3) and $sameText))";

        $missingValues = fn (QueryBuilder $needles) => $needles
            // @phpstan-ignore argument.type (generated alias, no user input)
            ->fromRaw("openjson(?) as $needle", [$json])
            ->whereNotExists(fn (QueryBuilder $items) => $items
                // @phpstan-ignore argument.type (column wrapped by the grammar, generated alias)
                ->fromRaw("openjson($field$path) as $item")
                // @phpstan-ignore argument.type (generated aliases, no user input)
                ->whereRaw($sameValue));

        // contains: no missing value, not contains: at least one missing value
        $query->whereExists($missingValues, $connector, ! $not);
    }

    /**
     * Laravel sqlite grammar supports scalars only and compares floats as text, values are checked one by one.
     *
     * @param  Builder<*>  $query
     */
    private function addSqliteJsonContains(Builder $query, string $column, string $json, string $connector, bool $not): void
    {
        $alias = Utils::generateAlias('needle');
        $missingValues = fn (QueryBuilder $needles) => $needles
            // @phpstan-ignore argument.type (generated alias, no user input)
            ->fromRaw("json_each(?) as $alias", [$json])
            // @phpstan-ignore argument.type (generated alias, no user input)
            ->whereJsonDoesntContain($column, new Expression("$alias.value"));

        // contains: no missing value, not contains: at least one missing value
        $query->whereExists($missingValues, $connector, ! $not);
    }

    private function isRelation(Model $model, string $name): bool
    {
        return $model->isRelation($name) && $model->$name() instanceof Relation;
    }

    private function getLastJoin(QueryBuilder $query): JoinClause
    {
        return empty($query->joins)
            ? throw new LogicException('query has no join') // @codeCoverageIgnore
            : $query->joins[array_key_last($query->joins)];
    }
}
