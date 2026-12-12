<?php

namespace Comhon\EntityRequester\EntityRequest;

use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\EntitySchema;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Exceptions\InvalidConditionEnumValueException;
use Comhon\EntityRequester\Exceptions\InvalidConditionNullValueException;
use Comhon\EntityRequester\Exceptions\InvalidConditionValueException;
use Comhon\EntityRequester\Exceptions\InvalidEntityConditionException;
use Comhon\EntityRequester\Exceptions\InvalidOperatorForPropertyTypeException;
use Comhon\EntityRequester\Exceptions\InvalidRelationshipSortException;
use Comhon\EntityRequester\Exceptions\InvalidScopeParametersException;
use Comhon\EntityRequester\Exceptions\InvalidSortOptionException;
use Comhon\EntityRequester\Exceptions\InvalidToManySortException;
use Comhon\EntityRequester\Exceptions\InvalidToOneSortException;
use Comhon\EntityRequester\Exceptions\MorphEntitiesRequiredException;
use Comhon\EntityRequester\Exceptions\NonTraversablePropertyException;
use Comhon\EntityRequester\Exceptions\NotScopableException;
use Comhon\EntityRequester\Exceptions\PropertyNotFoundException;
use Comhon\EntityRequester\Exceptions\SchemaNotFoundException;
use Comhon\EntityRequester\Exceptions\UnknownMorphEntityException;
use Comhon\EntityRequester\Interfaces\EntitySchemaFactoryInterface;
use Comhon\EntityRequester\Interfaces\EnumSchemaFactoryInterface;
use InvalidArgumentException;

/**
 * @phpstan-import-type SortElement from EntityRequest
 */
class ConsistencyChecker
{
    private const TO_ONE_RELATIONSHIPS = [
        'belongs_to' => true,
        'has_one' => true,
        'has_one_through' => true,
        'morph_one' => true,
    ];

    private const OPERATORS_BY_PROPERTY_TYPE = [
        'object' => [ConditionOperator::HasKey, ConditionOperator::HasNotKey],
        'array' => [ConditionOperator::Contains, ConditionOperator::NotContains],
        'relationship' => [],
        'default' => [
            ConditionOperator::Equal, ConditionOperator::NotEqual,
            ConditionOperator::LessThan, ConditionOperator::LessThanOrEqual,
            ConditionOperator::GreaterThan, ConditionOperator::GreaterThanOrEqual,
            ConditionOperator::In, ConditionOperator::NotIn,
            ConditionOperator::Like, ConditionOperator::NotLike,
            ConditionOperator::Ilike, ConditionOperator::NotIlike,
        ],
    ];

    private const LIKE_OPERATORS = [
        ConditionOperator::Like, ConditionOperator::NotLike,
        ConditionOperator::Ilike, ConditionOperator::NotIlike,
    ];

    public function __construct(
        private EntitySchemaFactoryInterface $entitySchemaFactory,
        private EnumSchemaFactoryInterface $enumSchemaFactory,
    ) {}

    public function validate(EntityRequest $entityRequest): void
    {
        $schema = $this->entitySchemaFactory->get($entityRequest->getModelClass());

        if ($entityRequest->getFilter()) {
            $this->validateFilter($entityRequest->getFilter(), $schema, false);
        }

        if ($entityRequest->getSort()) {
            $this->validateSort($entityRequest->getSort(), $schema);
        }
    }

    private function validateFilter(AbstractCondition $filter, EntitySchema $schema, bool $insideObject): void
    {
        match (get_class($filter)) {
            Condition::class => $this->validateCondition($filter, $schema, $insideObject),
            Group::class => $this->validateGroup($filter, $schema, $insideObject),
            EntityCondition::class => $this->validateEntityCondition($filter, $schema, $insideObject),
            MorphCondition::class => $this->validateMorphCondition($filter, $schema, $insideObject),
            Scope::class => $this->validateScope($filter, $schema, $insideObject),
            default => throw new InvalidArgumentException('Unsupported condition class '.get_class($filter)),
        };
    }

    private function validateCondition(Condition $condition, EntitySchema $schema, bool $insideObject): void
    {
        $property = $schema->getProperty($condition->getProperty());
        if (! $property) {
            throw new PropertyNotFoundException($condition->getProperty(), $schema->getId());
        }
        $propertyType = $property['type'];
        $operator = $condition->getOperator();

        $allowedOperators = self::OPERATORS_BY_PROPERTY_TYPE[$propertyType] ?? self::OPERATORS_BY_PROPERTY_TYPE['default'];
        if (! in_array($operator, $allowedOperators)) {
            throw new InvalidOperatorForPropertyTypeException($operator, $propertyType, $allowedOperators);
        }

        if ($propertyType === 'object') {
            $this->validateJsonKeyPath($condition, $property);

            return;
        }

        // contains values are checked against the array items, json null included
        $isArray = $propertyType === 'array';
        $type = $isArray ? ($property['items']['type'] ?? null) : $propertyType;
        // condition values are scalars, they can't match object items
        if ($type === 'object') {
            throw new InvalidOperatorForPropertyTypeException($operator, 'array of objects', []);
        }
        $enum = $isArray ? ($property['items']['enum'] ?? null) : ($property['enum'] ?? null);
        $acceptsNull = $isArray || $operator === ConditionOperator::Equal || $operator === ConditionOperator::NotEqual;
        $isLike = in_array($operator, self::LIKE_OPERATORS);
        // json values are compared with their json type, numeric strings would never match numbers
        $acceptsNumericString = ! $isArray && ! $insideObject;
        $value = $condition->getValue();

        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item === null) {
                if (! $acceptsNull) {
                    throw new InvalidConditionNullValueException($condition->getProperty(), $operator);
                }

                continue;
            }
            if ($isLike) {
                if (! is_string($item)) {
                    throw new InvalidConditionValueException($condition->getProperty(), 'string');
                }

                continue;
            }
            $isValid = $this->isValidType($item, $type) || ($acceptsNumericString && $this->isNumericString($item, $type));
            if (! $isValid) {
                throw new InvalidConditionValueException($condition->getProperty(), (string) $type);
            }
            if ($enum !== null && (! (is_string($item) || is_int($item)) || ! $this->enumSchemaFactory->get($enum)->hasCase($item))) {
                throw new InvalidConditionEnumValueException($condition->getProperty(), $enum);
            }
        }
    }

    /**
     * every key of the path must be described in the object schemas, an indexed key must be an array
     *
     * @param  array<string, mixed>  $property
     */
    private function validateJsonKeyPath(Condition $condition, array $property): void
    {
        $path = $condition->getValue();
        if (! JsonKeyPath::isValid($path)) {
            throw new InvalidConditionValueException($condition->getProperty(), 'json key path');
        }
        $entity = JsonKeyPath::childEntity($property, false);
        if ($entity === null) {
            throw new NonTraversablePropertyException($condition->getProperty());
        }
        $segments = JsonKeyPath::segments($path);

        foreach ($segments as $i => [$key, $hasIndex]) {
            $schema = $this->entitySchemaFactory->get($entity);
            $keyProperty = $schema->getProperty($key);
            if (! $keyProperty) {
                throw new PropertyNotFoundException($key, $schema->getId());
            }
            if ($hasIndex && $keyProperty['type'] !== 'array') {
                throw new NonTraversablePropertyException($key);
            }
            if ($i === count($segments) - 1) {
                break;
            }
            $entity = JsonKeyPath::childEntity($keyProperty, $hasIndex);
            if ($entity === null) {
                throw new NonTraversablePropertyException($key);
            }
        }
    }

    private function validateGroup(Group $group, EntitySchema $schema, bool $insideObject): void
    {
        foreach ($group->getConditions() as $condition) {
            $this->validateFilter($condition, $schema, $insideObject);
        }
    }

    private function validateEntityCondition(EntityCondition $condition, EntitySchema $schema, bool $insideObject): void
    {
        $propertyId = $condition->getProperty();
        $property = $schema->getProperty($propertyId);

        if (! $property) {
            throw new PropertyNotFoundException($propertyId, $schema->getId());
        }

        if (($property['relationship_type'] ?? null) === 'morph_to') {
            if ($condition->getFilter()) {
                throw new MorphEntitiesRequiredException($propertyId);
            }

            return;
        }

        if (! isset($property['entity'])) {
            throw new InvalidEntityConditionException(
                'property_no_entity_condition_filtering', ['property' => $propertyId]
            );
        }

        if ($property['type'] === 'object') {
            if ($condition->getOperator() === EntityConditionOperator::HasNot && $condition->getFilter()) {
                throw new InvalidEntityConditionException(
                    'has_not_filter_not_supported_on_object', ['property' => $propertyId]
                );
            }
            if ($condition->getCountOperator() !== null || $condition->getCount() !== null) {
                throw new InvalidEntityConditionException(
                    'count_options_not_supported_on_object', ['property' => $propertyId]
                );
            }
        }

        $filter = $condition->getFilter();
        if ($filter) {
            $childSchema = $this->entitySchemaFactory->get($property['entity']);
            $this->validateFilter($filter, $childSchema, $property['type'] === 'object');
        }
    }

    private function validateMorphCondition(MorphCondition $condition, EntitySchema $schema, bool $insideObject): void
    {
        if ($insideObject) {
            throw new InvalidEntityConditionException(
                'morph_condition_not_supported_in_object'
            );
        }

        $propertyId = $condition->getProperty();
        $property = $schema->getProperty($propertyId);

        if (! $property) {
            throw new PropertyNotFoundException($propertyId, $schema->getId());
        }

        if (($property['relationship_type'] ?? null) !== 'morph_to') {
            throw new InvalidEntityConditionException(
                'property_not_morph_to', ['property' => $propertyId]
            );
        }

        $filter = $condition->getFilter();
        foreach ($condition->getEntities() as $entityName) {
            try {
                $entitySchema = $this->entitySchemaFactory->get($entityName);
            } catch (SchemaNotFoundException) {
                throw new UnknownMorphEntityException($entityName);
            }
            if ($filter) {
                $this->validateFilter($filter, $entitySchema, false);
            }
        }
    }

    private function validateScope(Scope $scope, EntitySchema $schema, bool $insideObject): void
    {
        if ($insideObject) {
            throw new InvalidEntityConditionException(
                'scope_not_supported_in_object'
            );
        }

        $scopeName = $scope->getName();
        $scopeSchema = $schema->getScope($scopeName);
        if (! $scopeSchema) {
            throw new NotScopableException($scopeName);
        }

        $this->validateScopeParameters($scopeName, $scope->getParameters() ?? [], $scopeSchema['parameters'] ?? []);
    }

    /**
     * @param  list<mixed>  $values
     * @param  list<array<string, mixed>>  $parameterSchemas
     */
    private function validateScopeParameters(string $scopeName, array $values, array $parameterSchemas): void
    {
        if (count($values) > count($parameterSchemas)) {
            throw new InvalidScopeParametersException($scopeName);
        }

        foreach ($parameterSchemas as $index => $paramSchema) {
            if (! array_key_exists($index, $values)) {
                throw new InvalidScopeParametersException($scopeName);
            }

            $value = $values[$index];

            if ($value === null) {
                if (! ($paramSchema['nullable'] ?? false)) {
                    throw new InvalidScopeParametersException($scopeName);
                }

                continue;
            }

            $type = $paramSchema['type'] ?? null;
            if (! $this->isValidType($value, $type)) {
                throw new InvalidScopeParametersException($scopeName);
            }

            if (isset($paramSchema['enum'])) {
                $enumSchema = $this->enumSchemaFactory->get($paramSchema['enum']);
                if (! $enumSchema->hasCase($value)) {
                    throw new InvalidScopeParametersException($scopeName);
                }
            }
        }
    }

    /**
     * numbers and 0/1 booleans may be sent as strings, like laravel returns decimals or like query strings carry them
     */
    private function isNumericString(mixed $value, ?string $type): bool
    {
        return is_string($value) && match ($type) {
            'integer' => preg_match('/^-?\d+$/D', $value) === 1 && filter_var($value, FILTER_VALIDATE_INT) !== false,
            'float' => preg_match('/^-?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $value) === 1 && is_finite((float) $value),
            'boolean' => $value === '0' || $value === '1',
            default => false,
        };
    }

    private function isValidType(mixed $value, ?string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'datetime', 'date', 'time' => is_string($value),
            default => true,
        };
    }

    /**
     * @param  list<SortElement>  $sort
     */
    private function validateSort(array $sort, EntitySchema $schema): void
    {
        foreach ($sort as $sortElement) {
            $this->validateSortElement($sortElement, $schema);
        }
    }

    /**
     * @param  SortElement  $sortElement
     */
    private function validateSortElement(array $sortElement, EntitySchema $schema): void
    {
        $segments = explode('.', $sortElement['property']);
        $currentSchema = $schema;
        $insideObject = false;
        $throughRelationship = false;
        $isToOne = true;

        foreach ($segments as $i => $segment) {
            $property = $currentSchema->getProperty($segment);
            if (! $property) {
                throw new PropertyNotFoundException($segment, $currentSchema->getId());
            }
            if ($property['type'] === 'relationship') {
                $throughRelationship = true;
            }

            if ($i < count($segments) - 1) {
                if (! isset($property['entity'])) {
                    throw new NonTraversablePropertyException($segment);
                }
                $relationshipType = $property['relationship_type'] ?? null;
                if ($isToOne && $relationshipType && ! isset(self::TO_ONE_RELATIONSHIPS[$relationshipType])) {
                    $isToOne = false;
                }
                $currentSchema = $this->entitySchemaFactory->get($property['entity']);
                $insideObject = $property['type'] === 'object';
            }
        }

        // filter and aggregation select the related values to sort on, without relationship there is a single value
        if (! $throughRelationship && (isset($sortElement['filter']) || isset($sortElement['aggregation']))) {
            throw new InvalidSortOptionException($sortElement['property']);
        }

        // a relationship as last segment can only be counted
        if (($property['type'] ?? null) === 'relationship') {
            if (! isset($property['entity'])) {
                throw new NonTraversablePropertyException($segments[count($segments) - 1]);
            }
            if (($sortElement['aggregation'] ?? null) !== AggregationFunction::Count) {
                throw new InvalidRelationshipSortException($sortElement['property']);
            }
            $currentSchema = $this->entitySchemaFactory->get($property['entity']);
        } elseif (! $isToOne && ! isset($sortElement['aggregation'])) {
            throw new InvalidToManySortException($sortElement['property']);
        } elseif ($isToOne && isset($sortElement['aggregation'])) {
            throw new InvalidToOneSortException($sortElement['property']);
        }

        if (isset($sortElement['filter'])) {
            $this->validateFilter($sortElement['filter'], $currentSchema, $insideObject);
        }
    }
}
