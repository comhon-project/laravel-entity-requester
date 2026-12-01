<?php

namespace Comhon\EntityRequester\EntityRequest;

use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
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
            throw new RequestLimitExceededException('sort_max_elements_exceeded', $maxSorts);
        }

        $maxDepth = $this->getLimit('max_depth');
        $maxConditions = $this->getLimit('max_filter_conditions');
        if ($maxDepth === null && $maxConditions === null) {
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
                [$filterDepth, $count] = $this->measure($filter);
                $depth += $filterDepth;
                $conditionCount += $count;
            }
            if ($maxDepth !== null && $depth > $maxDepth) {
                throw new RequestLimitExceededException('max_depth_exceeded', $maxDepth);
            }
        }

        if ($maxConditions !== null && $conditionCount > $maxConditions) {
            throw new RequestLimitExceededException('filter_max_conditions_exceeded', $maxConditions);
        }
    }

    /**
     * groups are not counted, they cost nothing on the database side
     *
     * @return array{int, int} [entity conditions depth, number of conditions]
     */
    private function measure(AbstractCondition $filter): array
    {
        if ($filter instanceof Group) {
            $depth = $count = 0;
            foreach ($filter->getConditions() as $child) {
                [$childDepth, $childCount] = $this->measure($child);
                $depth = max($depth, $childDepth);
                $count += $childCount;
            }

            return [$depth, $count];
        }

        if ($filter instanceof EntityCondition) {
            [$depth, $count] = $filter->getFilter() ? $this->measure($filter->getFilter()) : [0, 0];

            return [$depth + 1, $count + 1];
        }

        return [0, 1];
    }

    private function getLimit(string $name): ?int
    {
        $limit = config("entity-requester.limits.$name");

        return $limit === null || (is_int($limit) && $limit >= 0)
            ? $limit
            : throw new LogicException("config 'entity-requester.limits.$name' must be a non-negative integer or null");
    }
}
