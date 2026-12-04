<?php

namespace Comhon\EntityRequester\EntityRequest;

use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Exceptions\RequestLimitExceededException;
use LogicException;

class LimitChecker
{
    /**
     * verify that entity request doesn't exceed configured limits
     */
    public function validate(EntityRequest $entityRequest): void
    {
        $sort = $entityRequest->getSort();
        $maxSorts = $this->getLimit('max_sorts');
        if ($maxSorts !== null && count($sort) > $maxSorts) {
            throw new RequestLimitExceededException('max_sorts_exceeded', $maxSorts);
        }

        $maxDepth = $this->getLimit('max_depth');
        $maxConditions = $this->getLimit('max_conditions');
        $maxValuesPerCondition = $this->getLimit('max_values_per_condition');
        if ($maxDepth === null && $maxConditions === null && $maxValuesPerCondition === null) {
            return;
        }

        // [depth before the filter, filter], a sort filter applies at the end of the sort path
        $paths = [[0, $entityRequest->getFilter()]];
        foreach ($sort as $sortElement) {
            $paths[] = [substr_count($sortElement['property'], '.'), $sortElement['filter'] ?? null];
        }
        $conditionCount = 0;

        foreach ($paths as [$depth, $filter]) {
            if ($filter) {
                [$filterDepth, $currentConditionCount, $currentMaxValuesPerCondition] = $this->measure($filter);
                $depth += $filterDepth;
                $conditionCount += $currentConditionCount;
                if ($maxValuesPerCondition !== null && $currentMaxValuesPerCondition > $maxValuesPerCondition) {
                    throw new RequestLimitExceededException('max_values_per_condition_exceeded', $maxValuesPerCondition);
                }
            }
            if ($maxDepth !== null && $depth > $maxDepth) {
                throw new RequestLimitExceededException('max_depth_exceeded', $maxDepth);
            }
        }

        if ($maxConditions !== null && $conditionCount > $maxConditions) {
            throw new RequestLimitExceededException('max_conditions_exceeded', $maxConditions);
        }
    }

    /**
     * groups are not counted, they cost nothing on the database side
     *
     * @return array{int, int, int} [entity conditions depth, number of conditions, max values per list condition]
     */
    private function measure(AbstractCondition $filter): array
    {
        if ($filter instanceof Group) {
            $depth = 0;
            $conditionCount = 0;
            $maxValuesPerCondition = 0;
            foreach ($filter->getConditions() as $child) {
                [$childDepth, $childConditionCount, $childMaxValuesPerCondition] = $this->measure($child);
                $depth = max($depth, $childDepth);
                $conditionCount += $childConditionCount;
                $maxValuesPerCondition = max($maxValuesPerCondition, $childMaxValuesPerCondition);
            }

            return [$depth, $conditionCount, $maxValuesPerCondition];
        }

        if ($filter instanceof EntityCondition) {
            [$depth, $conditionCount, $maxValuesPerCondition] = $filter->getFilter() ? $this->measure($filter->getFilter()) : [0, 0, 0];

            return [$depth + 1, $conditionCount + 1, $maxValuesPerCondition];
        }

        if (! $filter instanceof Condition) {
            return [0, 1, 0];
        }
        $values = $filter->getValue();

        return match ($filter->getOperator()) {
            ConditionOperator::In, ConditionOperator::NotIn => is_array($values)
                ? [0, 1, count($values)]
                : throw new LogicException("value of '{$filter->getOperator()->value}' condition must be an array"),
            ConditionOperator::Contains, ConditionOperator::NotContains => [0, 1, is_array($values) ? count($values) : 1],
            default => [0, 1, 0],
        };
    }

    private function getLimit(string $name): ?int
    {
        $limit = config("entity-requester.limits.$name");

        return $limit === null || (is_int($limit) && $limit >= 0)
            ? $limit
            : throw new LogicException("config 'entity-requester.limits.$name' must be a non-negative integer or null");
    }
}
