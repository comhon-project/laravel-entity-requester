<?php

namespace Comhon\EntityRequester\DTOs;

use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Enums\OrderDirection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * @phpstan-type SortElement array{
 *     property: string,
 *     order: OrderDirection,
 *     filter?: ?AbstractCondition,
 *     aggregation?: ?AggregationFunction,
 * }
 */
class EntityRequest
{
    private ?AbstractCondition $filter = null;

    /**
     * @var list<SortElement>
     */
    private array $sort = [];

    /**
     * @var class-string<Model>
     */
    private string $modelClass;

    public function __construct(string $modelClass)
    {
        if (! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException('model class must be instance of '.Model::class);
        }
        $this->modelClass = $modelClass;
    }

    /**
     * get requested model fully qualified class name
     *
     * @return class-string<Model>
     */
    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    public function getFilter(): ?AbstractCondition
    {
        return $this->filter;
    }

    public function setFilter(AbstractCondition $filter): void
    {
        $this->filter = $filter;
    }

    /**
     * @param  AbstractCondition[]|AbstractCondition  $filters
     */
    public function addFilter(array|AbstractCondition $filters, bool $and = true): static
    {
        if (! is_array($filters)) {
            $filters = [$filters];
        }
        if (count($filters) == 0) {
            return $this;
        }
        $operator = $and ? GroupOperator::And : GroupOperator::Or;
        if (! $this->filter instanceof Group || $this->filter->getOperator() != $operator) {
            $currentFilter = $this->filter;
            $this->filter = new Group($operator);
            if ($currentFilter) {
                $this->filter->add($currentFilter);
            }
        }
        foreach ($filters as $filter) {
            // @phpstan-ignore instanceof.alwaysTrue (PHP doesn't enforce array item types, runtime check is needed)
            if (! ($filter instanceof AbstractCondition)) {
                throw new InvalidArgumentException('each filters element must be instance of AbstractCondition');
            }
            $this->filter->add($filter);
        }

        return $this;
    }

    /**
     * @return list<SortElement>
     */
    public function getSort(): array
    {
        return $this->sort;
    }

    /**
     * @param  list<SortElement>  $sort
     */
    public function setSort(array $sort): void
    {
        $this->sort = $sort;
    }

    public function addSort(
        string $property,
        OrderDirection $order = OrderDirection::Asc,
        ?AbstractCondition $filter = null,
        ?AggregationFunction $aggregation = null,
    ): void {
        $this->sort[] = [
            'property' => $property,
            'order' => $order,
            'filter' => $filter,
            'aggregation' => $aggregation,
        ];
    }
}
