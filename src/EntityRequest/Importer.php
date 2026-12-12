<?php

namespace Comhon\EntityRequester\EntityRequest;

use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\ConditionType;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Enums\MathOperator;
use Comhon\EntityRequester\Enums\OrderDirection;
use Comhon\EntityRequester\Exceptions\EnumValueException;
use Comhon\EntityRequester\Exceptions\InvalidConditionOperatorException;
use Comhon\EntityRequester\Exceptions\MalformedValueException;
use Comhon\EntityRequester\Exceptions\MissingValueException;
use Comhon\ModelResolverContract\ModelResolverInterface;
use InvalidArgumentException;

/**
 * @phpstan-import-type SortElement from EntityRequest
 *
 * @phpstan-type Stack list<string|int>
 */
class Importer
{
    public function __construct(
        private ModelResolverInterface $modelResolver,
    ) {}

    private function isOperatorSupported(ConditionOperator $operator, string $driver): bool
    {
        return $operator === ConditionOperator::Ilike || $operator === ConditionOperator::NotIlike
            ? $driver === 'pgsql'
            : true;
    }

    /**
     * @return ConditionOperator[]
     */
    private function getSupportedOperators(string $driver): array
    {
        return array_filter(ConditionOperator::cases(), fn ($op) => $this->isOperatorSupported($op, $driver));
    }

    /**
     * @param  array<string, mixed>  $data  raw entity request inputs
     */
    public function import(array $data, ?string $modelClass = null): EntityRequest
    {
        foreach (['entity', 'filter', 'sort'] as $key) {
            if (isset($data[$key])) {
                $this->checkValidValues($data[$key], [$key]);
            }
        }
        $resolvedClass = null;
        if (isset($data['entity'])) {
            if (! is_string($data['entity'])) {
                throw new MalformedValueException('entity', 'string');
            }
            $resolvedClass = $this->modelResolver->getClass($data['entity']);
            if (! $resolvedClass) {
                throw new MalformedValueException('entity', 'entity name');
            }
        } elseif ($modelClass) {
            $resolvedClass = $modelClass;
        } else {
            throw new MissingValueException($this->getStack('entity', []));
        }

        if ($modelClass && $modelClass != $resolvedClass) {
            throw new InvalidArgumentException('entity and model class mismatch');
        }

        $entityRequest = new EntityRequest($resolvedClass);
        // relationship subqueries run on the root query connection, so the root driver applies to the whole request
        $modelClass = $entityRequest->getModelClass();
        $driver = (new $modelClass)->getConnection()->getDriverName();

        if (isset($data['filter'])) {
            $entityRequest->setFilter($this->importFilter($data['filter'], ['filter'], $driver));
        }
        if (isset($data['sort'])) {
            $entityRequest->setSort($this->importSort($data['sort'], ['sort'], $driver));
        }

        return $entityRequest;
    }

    /**
     * @param  Stack  $stack
     */
    private function importFilter(mixed $filter, array $stack, string $driver): AbstractCondition
    {
        if (! is_array($filter)) {
            throw new MalformedValueException(implode('.', $stack), 'array');
        }
        if (! isset($filter['type'])) {
            throw new MissingValueException($this->getStack('type', $stack));
        }

        return match ($filter['type']) {
            ConditionType::Condition->value => $this->importCondition($filter, $stack, $driver),
            ConditionType::Group->value => $this->importGroup($filter, $stack, $driver),
            ConditionType::EntityCondition->value => $this->importEntityCondition($filter, $stack, $driver),
            ConditionType::Scope->value => $this->importScope($filter, $stack),
            default => throw new EnumValueException($this->getStack('type', $stack), ConditionType::class)
        };
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  Stack  $stack
     */
    private function importCondition(array $filter, array $stack, string $driver): Condition
    {
        if (! isset($filter['property'])) {
            throw new MissingValueException($this->getStack('property', $stack));
        }
        if (! is_string($filter['property'])) {
            throw new MalformedValueException($this->getStack('property', $stack), 'string');
        }
        $operator = ConditionOperator::Equal;
        if (isset($filter['operator'])) {
            if (! is_string($filter['operator'])) {
                throw new InvalidConditionOperatorException($this->getStack('operator', $stack), $this->getSupportedOperators($driver));
            }
            $operator = ConditionOperator::tryFrom(strtolower($filter['operator']));
            if (! $operator || ! $this->isOperatorSupported($operator, $driver)) {
                throw new InvalidConditionOperatorException($this->getStack('operator', $stack), $this->getSupportedOperators($driver));
            }
        }
        if (! array_key_exists('value', $filter)) {
            throw new MissingValueException($this->getStack('value', $stack));
        }
        $needArrayValue = $operator == ConditionOperator::In || $operator == ConditionOperator::NotIn;
        $acceptBothTypes = $operator == ConditionOperator::Contains || $operator == ConditionOperator::NotContains;
        $value = $filter['value'];
        $isScalar = is_scalar($value) || is_null($value);

        if ($needArrayValue || ($acceptBothTypes && ! $isScalar)) {
            if (! is_array($value)) {
                throw new MalformedValueException($this->getStack('value', $stack), 'array');
            }
            if (! array_is_list($value)) {
                throw new MalformedValueException($this->getStack('value', $stack), 'array list');
            }
            foreach ($value as $item) {
                if (! is_scalar($item) && ! is_null($item)) {
                    throw new MalformedValueException($this->getStack('value', $stack), 'array of scalars');
                }
            }
        } elseif ($operator == ConditionOperator::HasKey || $operator == ConditionOperator::HasNotKey) {
            if (! JsonKeyPath::isValid($value)) {
                throw new MalformedValueException($this->getStack('value', $stack), 'json key path');
            }
        } elseif (! $isScalar) {
            throw new MalformedValueException($this->getStack('value', $stack), 'scalar');
        }

        return new Condition($filter['property'], $operator, $value);
    }

    /**
     * reject keys and strings that are not valid utf-8, strings with null characters and floats that are not finite, arrays are checked recursively
     *
     * @param  Stack  $stack
     */
    private function checkValidValues(mixed $value, array $stack): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key) && ! mb_check_encoding($key, 'UTF-8')) {
                    throw new MalformedValueException(implode('.', $stack), 'array with utf-8 keys');
                }
                $this->checkValidValues($item, [...$stack, $key]);
            }
        } elseif (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            throw new MalformedValueException(implode('.', $stack), 'utf-8 string');
        } elseif (is_string($value) && str_contains($value, "\0")) {
            throw new MalformedValueException(implode('.', $stack), 'string without null character');
        } elseif (is_float($value) && ! is_finite($value)) {
            throw new MalformedValueException(implode('.', $stack), 'finite number');
        }
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  Stack  $stack
     */
    private function importGroup(array $filter, array $stack, string $driver): Group
    {
        if (! isset($filter['operator'])) {
            throw new MissingValueException($this->getStack('operator', $stack));
        }
        if (! is_string($filter['operator'])) {
            throw new EnumValueException($this->getStack('operator', $stack), GroupOperator::class);
        }
        $operator = GroupOperator::tryFrom(strtolower($filter['operator']));
        if (! $operator) {
            throw new EnumValueException($this->getStack('operator', $stack), GroupOperator::class);
        }
        $group = new Group($operator);

        if (isset($filter['filters'])) {
            if (! is_array($filter['filters'])) {
                throw new MalformedValueException($this->getStack('filters', $stack), 'array');
            }
            if (! array_is_list($filter['filters'])) {
                throw new MalformedValueException($this->getStack('filters', $stack), 'array list');
            }
            $stack[] = 'filters';
            foreach ($filter['filters'] as $key => $filter) {
                $stack[] = $key;
                $group->add($this->importFilter($filter, $stack, $driver));
                array_pop($stack);
            }
        }

        return $group;
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  Stack  $stack
     */
    private function importEntityCondition(array $filter, array $stack, string $driver): EntityCondition
    {
        if (! isset($filter['property'])) {
            throw new MissingValueException($this->getStack('property', $stack));
        }
        if (! is_string($filter['property'])) {
            throw new MalformedValueException($this->getStack('property', $stack), 'string');
        }
        if (! isset($filter['operator'])) {
            throw new MissingValueException($this->getStack('operator', $stack));
        }
        if (! is_string($filter['operator'])) {
            throw new EnumValueException($this->getStack('operator', $stack), EntityConditionOperator::class);
        }
        $operator = EntityConditionOperator::tryFrom(strtolower($filter['operator']));
        if (! $operator) {
            throw new EnumValueException($this->getStack('operator', $stack), EntityConditionOperator::class);
        }
        $countOperator = null;
        if (isset($filter['count_operator'])) {
            if (! is_string($filter['count_operator'])) {
                throw new EnumValueException($this->getStack('count_operator', $stack), MathOperator::class);
            }
            $countOperator = MathOperator::tryFrom($filter['count_operator']);
            if (! $countOperator) {
                throw new EnumValueException($this->getStack('count_operator', $stack), MathOperator::class);
            }
        }
        $count = null;
        if (isset($filter['count'])) {
            $count = $filter['count'];
            if (! is_int($count) || $count < 1) {
                throw new MalformedValueException($this->getStack('count', $stack), 'integer greater than 0');
            }
        }
        $entities = ! empty($filter['entities'] ?? null)
            ? $this->importEntities($filter['entities'], $stack)
            : null;

        $importedFilter = isset($filter['filter'])
            ? $this->importFilter($filter['filter'], [...$stack, 'filter'], $driver)
            : null;

        return $entities !== null
            ? new MorphCondition(
                $filter['property'],
                $operator,
                $entities,
                $importedFilter,
                $countOperator,
                $count,
            )
            : new EntityCondition(
                $filter['property'],
                $operator,
                $importedFilter,
                $countOperator,
                $count,
            );
    }

    /**
     * @param  Stack  $stack
     * @return string[]
     */
    private function importEntities(mixed $entities, array $stack): array
    {
        if (! is_array($entities) || empty($entities)) {
            throw new MalformedValueException($this->getStack('entities', $stack), 'non-empty array of strings');
        }
        foreach ($entities as $entityName) {
            if (! is_string($entityName)) {
                throw new MalformedValueException($this->getStack('entities', $stack), 'non-empty array of strings');
            }
        }

        // each entity produces its own subquery, duplicates would only repeat them
        return array_values(array_unique($entities));
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  Stack  $stack
     */
    private function importScope(array $filter, array $stack): Scope
    {
        if (! isset($filter['name'])) {
            throw new MissingValueException($this->getStack('name', $stack));
        }
        if (! is_string($filter['name'])) {
            throw new MalformedValueException($this->getStack('name', $stack), 'string');
        }
        if (isset($filter['parameters'])) {
            if (! is_array($filter['parameters'])) {
                throw new MalformedValueException($this->getStack('parameters', $stack), 'array');
            }
            if (! array_is_list($filter['parameters'])) {
                throw new MalformedValueException($this->getStack('parameters', $stack), 'array list');
            }
        }

        return new Scope($filter['name'], $filter['parameters'] ?? null);
    }

    /**
     * @param  Stack  $stack
     * @return list<SortElement>
     */
    private function importSort(mixed $sort, array $stack, string $driver): array
    {
        if (! is_array($sort)) {
            throw new MalformedValueException('sort', 'array');
        }
        if (! array_is_list($sort)) {
            throw new MalformedValueException('sort', 'array list');
        }
        $imported = [];
        foreach ($sort as $key => $sortElement) {
            if (! is_array($sortElement)) {
                throw new MalformedValueException($this->getStack($key, $stack), 'array');
            }
            $stack[] = $key;
            $imported[] = $this->importSortElement($sortElement, $stack, $driver);
            array_pop($stack);
        }

        return $imported;
    }

    /**
     * @param  array<string, mixed>  $sort
     * @param  Stack  $stack
     * @return SortElement
     */
    private function importSortElement(array $sort, array $stack, string $driver): array
    {
        if (! isset($sort['property'])) {
            throw new MissingValueException($this->getStack('property', $stack));
        }
        if (! is_string($sort['property'])) {
            throw new MalformedValueException($this->getStack('property', $stack), 'string');
        }
        $property = $sort['property'];
        $order = OrderDirection::Asc;
        if (isset($sort['order'])) {
            if (! is_string($sort['order'])) {
                throw new EnumValueException($this->getStack('order', $stack), OrderDirection::class);
            }
            $order = OrderDirection::tryFrom(strtolower($sort['order']));
            if (! $order) {
                throw new EnumValueException($this->getStack('order', $stack), OrderDirection::class);
            }
        }
        $builtSort = [
            'property' => $property,
            'order' => $order,
        ];
        if (isset($sort['filter'])) {
            if (! is_array($sort['filter'])) {
                throw new MalformedValueException($this->getStack('filter', $stack), 'array');
            }
            $stack[] = 'filter';
            $builtSort['filter'] = $this->importFilter($sort['filter'], $stack, $driver);
        }
        if (isset($sort['aggregation'])) {
            if (! is_string($sort['aggregation'])) {
                throw new EnumValueException($this->getStack('aggregation', $stack), AggregationFunction::class);
            }
            $aggregation = AggregationFunction::tryFrom(strtolower($sort['aggregation']));
            if (! $aggregation) {
                throw new EnumValueException($this->getStack('aggregation', $stack), AggregationFunction::class);
            }
            $builtSort['aggregation'] = $aggregation;
        }

        return $builtSort;
    }

    /**
     * @param  Stack  $stack
     */
    private function getStack(string|int $property, array $stack): string
    {
        $stack[] = $property;

        return implode('.', $stack);
    }
}
