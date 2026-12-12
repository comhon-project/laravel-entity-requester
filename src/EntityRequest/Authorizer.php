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
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Exceptions\InvalidConditionValueException;
use Comhon\EntityRequester\Exceptions\InvalidEntityConditionException;
use Comhon\EntityRequester\Exceptions\NotFiltrableException;
use Comhon\EntityRequester\Exceptions\NotScopableException;
use Comhon\EntityRequester\Exceptions\NotSortableException;
use Comhon\EntityRequester\Interfaces\EntityRequestAuthorizerInterface;
use Comhon\EntityRequester\Interfaces\EntitySchemaFactoryInterface;
use Comhon\EntityRequester\Interfaces\RequestSchemaFactoryInterface;
use InvalidArgumentException;

class Authorizer implements EntityRequestAuthorizerInterface
{
    public function __construct(
        private RequestSchemaFactoryInterface $requestSchemaFactory,
        private EntitySchemaFactoryInterface $entitySchemaFactory,
    ) {}

    /**
     * verify if entity request is authorized
     */
    public function authorize(EntityRequest $entityRequest): void
    {
        $this->authorizeSort($entityRequest);

        if ($entityRequest->getFilter()) {
            $entitySchema = $this->entitySchemaFactory->get($entityRequest->getModelClass());
            $this->authorizeFilter($entitySchema, $entityRequest->getFilter());
        }
    }

    private function authorizeSort(EntityRequest $entityRequest): void
    {
        if (empty($entityRequest->getSort())) {
            return;
        }
        $class = $entityRequest->getModelClass();
        $entitySchema = $this->entitySchemaFactory->get($class);
        foreach ($entityRequest->getSort() as $sortElement) {
            $segments = explode('.', $sortElement['property']);
            $this->authorizeSortPath($entitySchema, $segments, $sortElement['filter'] ?? null);
        }
    }

    private function authorizeFilter(EntitySchema $entitySchema, AbstractCondition $filter): void
    {
        match (get_class($filter)) {
            Condition::class => $this->authorizeCondition($entitySchema, $filter),
            Group::class => $this->authorizeGroup($entitySchema, $filter),
            EntityCondition::class => $this->authorizeEntityCondition($entitySchema, $filter),
            MorphCondition::class => $this->authorizeMorphCondition($entitySchema, $filter),
            Scope::class => $this->authorizeScope($entitySchema, $filter),
            default => throw new InvalidArgumentException('Unsupported condition class '.get_class($filter)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizeFiltrableProperty(EntitySchema $entitySchema, string $propertyId): array
    {
        $property = $entitySchema->getProperty($propertyId);
        if (! $property) {
            throw new NotFiltrableException($propertyId);
        }

        $requestSchema = $this->requestSchemaFactory->get($entitySchema->getId());
        if (! $requestSchema->isFiltrable($propertyId)) {
            throw new NotFiltrableException($propertyId);
        }

        return $property;
    }

    private function authorizeCondition(EntitySchema $entitySchema, Condition $condition): void
    {
        $property = $this->authorizeFiltrableProperty($entitySchema, $condition->getProperty());

        $operator = $condition->getOperator();
        if ($operator !== ConditionOperator::HasKey && $operator !== ConditionOperator::HasNotKey) {
            return;
        }
        $path = $condition->getValue();
        if (! JsonKeyPath::isValid($path)) {
            throw new InvalidConditionValueException($condition->getProperty(), 'json key path');
        }

        // a root that isn't a described object is rejected by the consistency checker with a precise error
        if (JsonKeyPath::childEntity($property, false) === null) {
            return;
        }

        $hasIndex = false;
        foreach (JsonKeyPath::segments($path) as [$key, $keyHasIndex]) {
            $entity = JsonKeyPath::childEntity($property, $hasIndex);
            if ($entity === null) {
                throw new NotFiltrableException($key);
            }
            $property = $this->authorizeFiltrableProperty($this->entitySchemaFactory->get($entity), $key);
            $hasIndex = $keyHasIndex;
        }
    }

    private function authorizeGroup(EntitySchema $entitySchema, Group $group): void
    {
        foreach ($group->getConditions() as $condition) {
            $this->authorizeFilter($entitySchema, $condition);
        }
    }

    private function authorizeEntityCondition(EntitySchema $entitySchema, EntityCondition $condition): void
    {
        $propertyId = $condition->getProperty();
        $property = $this->authorizeFiltrableProperty($entitySchema, $propertyId);
        $filter = $condition->getFilter();

        if (! $filter) {
            return;
        }

        if (! isset($property['entity'])) {
            throw new InvalidEntityConditionException(
                'property_no_entity_condition_filtering', ['property' => $propertyId]
            );
        }

        $childEntitySchema = $this->entitySchemaFactory->get($property['entity']);
        $this->authorizeFilter($childEntitySchema, $filter);
    }

    private function authorizeMorphCondition(EntitySchema $entitySchema, MorphCondition $condition): void
    {
        $propertyId = $condition->getProperty();
        $property = $this->authorizeFiltrableProperty($entitySchema, $propertyId);
        $filter = $condition->getFilter();

        $allowedEntities = $property['entities'] ?? [];
        foreach ($condition->getEntities() as $entityName) {
            if (! in_array($entityName, $allowedEntities)) {
                throw new InvalidEntityConditionException(
                    'entity_not_allowed_for_morph', ['entity' => $entityName, 'property' => $propertyId]
                );
            }
            if ($filter) {
                $entitySchema = $this->entitySchemaFactory->get($entityName);
                $this->authorizeFilter($entitySchema, $filter);
            }
        }
    }

    private function authorizeScope(EntitySchema $entitySchema, Scope $scope): void
    {
        $requestSchema = $this->requestSchemaFactory->get($entitySchema->getId());
        if (! $requestSchema->isScopable($scope->getName())) {
            throw new NotScopableException($scope->getName());
        }
    }

    /**
     * @param  list<string>  $segments
     */
    private function authorizeSortPath(EntitySchema $entitySchema, array $segments, ?AbstractCondition $filter = null): void
    {
        $currentEntitySchema = $entitySchema;

        for ($i = 0; $i < count($segments); $i++) {
            $segment = $segments[$i];

            $property = $currentEntitySchema->getProperty($segment);
            if (! $property) {
                throw new NotSortableException($segment);
            }

            $requestSchema = $this->requestSchemaFactory->get($currentEntitySchema->getId());
            if (! $requestSchema->isSortable($segment)) {
                throw new NotSortableException($segment);
            }

            $isLast = $i === count($segments) - 1;
            if (! $isLast && $property['type'] !== 'object' && $property['type'] !== 'relationship') {
                throw new NotSortableException($segments[$i + 1]);
            }
            if (! $isLast || $property['type'] === 'relationship') {
                // morph_to relationships are not traversable, they are rejected by the consistency checker
                if (! isset($property['entity'])) {
                    return;
                }
                $currentEntitySchema = $this->entitySchemaFactory->get($property['entity']);
            }
        }

        if ($filter) {
            $this->authorizeFilter($currentEntitySchema, $filter);
        }
    }
}
