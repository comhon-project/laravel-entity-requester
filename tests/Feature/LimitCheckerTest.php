<?php

namespace Tests\Feature\Feature;

use App\Models\User;
use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\EntityRequest\LimitChecker;
use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Enums\OrderDirection;
use Comhon\EntityRequester\Exceptions\RequestLimitExceededException;
use Comhon\EntityRequester\Facades\EntityRequestValidator;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LimitCheckerTest extends TestCase
{
    private function checker(): LimitChecker
    {
        return app(LimitChecker::class);
    }

    private function condition(): Condition
    {
        return new Condition('email', ConditionOperator::Equal, 'john@example.com');
    }

    /**
     * build given number of nested entity conditions, each one wrapped in a group
     */
    private function nested(int $depth): AbstractCondition
    {
        $filter = $this->condition();
        for ($i = 0; $i < $depth; $i++) {
            $entityCondition = new EntityCondition('posts', EntityConditionOperator::Has, $filter);
            $filter = (new Group(GroupOperator::And))->add($entityCondition);
        }

        return $filter;
    }

    /**
     * build a group containing given number of conditions
     */
    private function wide(int $count): Group
    {
        $group = new Group(GroupOperator::Or);
        for ($i = 0; $i < $count; $i++) {
            $group->add($this->condition());
        }

        return $group;
    }

    public function test_limits_are_disabled_by_default()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter((new Group(GroupOperator::And))->add($this->nested(50))->add($this->wide(500)));
        for ($i = 0; $i < 50; $i++) {
            $entityRequest->addSort('name');
        }

        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_within_limits()
    {
        config(['entity-requester.limits' => ['max_depth' => 2, 'max_conditions' => 4, 'max_sorts' => 2]]);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter($this->nested(2));
        $entityRequest->addSort('posts.name', OrderDirection::Asc, $this->condition(), AggregationFunction::Max);
        $entityRequest->addSort('name');

        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_groups_are_not_counted()
    {
        config(['entity-requester.limits' => ['max_depth' => 0, 'max_conditions' => 1]]);

        $filter = $this->condition();
        for ($i = 0; $i < 50; $i++) {
            $filter = (new Group(GroupOperator::And))->add($filter)->add(new Group(GroupOperator::Or));
        }
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter($filter);

        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_entity_condition_without_filter_counts_as_condition()
    {
        config(['entity-requester.limits.max_conditions' => 0]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of filter conditions (sort filters included) is 0');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('posts', EntityConditionOperator::Has));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_without_filter_counts_as_depth()
    {
        config(['entity-requester.limits.max_depth' => 0]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum depth (nested entity conditions and sort paths) is 0');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('posts', EntityConditionOperator::Has));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_depth_exceeded_in_filter()
    {
        config(['entity-requester.limits.max_depth' => 2]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum depth (nested entity conditions and sort paths) is 2');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter($this->nested(3));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_depth_exceeded_in_sort_filter()
    {
        config(['entity-requester.limits.max_depth' => 2]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum depth (nested entity conditions and sort paths) is 2');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.name', OrderDirection::Asc, $this->nested(2), AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_max_depth_exceeded_in_sort_path()
    {
        config(['entity-requester.limits.max_depth' => 1]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum depth (nested entity conditions and sort paths) is 1');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.name');
        $entityRequest->addSort('posts.tags.name');
        $this->checker()->validate($entityRequest);
    }

    public function test_max_conditions_exceeded()
    {
        config(['entity-requester.limits.max_conditions' => 5]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of filter conditions (sort filters included) is 5');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter($this->wide(6));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_conditions_counts_entity_conditions_and_scopes()
    {
        config(['entity-requester.limits.max_conditions' => 2]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of filter conditions (sort filters included) is 2');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter((new Group(GroupOperator::And))
            ->add(new EntityCondition('posts', EntityConditionOperator::Has, $this->condition()))
            ->add(new Scope('validated')));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_conditions_counts_sort_filters()
    {
        config(['entity-requester.limits.max_conditions' => 5]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of filter conditions (sort filters included) is 5');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter($this->wide(5));
        $entityRequest->addSort('posts.name', OrderDirection::Asc, $this->condition(), AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_max_values_per_condition_within_limit()
    {
        config(['entity-requester.limits.max_values_per_condition' => 3]);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter((new Group(GroupOperator::And))
            ->add(new Condition('id', ConditionOperator::In, [1, 2, 3]))
            ->add(new Condition('id', ConditionOperator::NotIn, [4, 5, 6]))
            ->add(new Condition('favorite_fruits', ConditionOperator::Contains, ['apple', 'orange', 'strawberry']))
            ->add(new Condition('favorite_fruits', ConditionOperator::NotContains, 'banana')));

        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public static function providerMaxValuesPerConditionExceeded(): array
    {
        return [
            [ConditionOperator::In],
            [ConditionOperator::NotIn],
            [ConditionOperator::Contains],
            [ConditionOperator::NotContains],
        ];
    }

    #[DataProvider('providerMaxValuesPerConditionExceeded')]
    public function test_max_values_per_condition_exceeded(ConditionOperator $operator)
    {
        config(['entity-requester.limits.max_values_per_condition' => 3]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of values in a condition is 3');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'posts',
            EntityConditionOperator::Has,
            (new Group(GroupOperator::And))->add(new Condition('id', $operator, [1, 2, 3, 4])),
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_values_per_condition_counts_scalar_contains_value()
    {
        config(['entity-requester.limits.max_values_per_condition' => 0]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of values in a condition is 0');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('favorite_fruits', ConditionOperator::Contains, 'apple'));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_values_per_condition_exceeded_in_sort_filter()
    {
        config(['entity-requester.limits.max_values_per_condition' => 3]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of values in a condition is 3');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.name', OrderDirection::Asc, new Condition('id', ConditionOperator::In, [1, 2, 3, 4]), AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_non_array_in_value_throws()
    {
        config(['entity-requester.limits.max_values_per_condition' => 3]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("value of 'in' condition must be an array");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('id', ConditionOperator::In, 1));
        $this->checker()->validate($entityRequest);
    }

    public function test_max_sorts_exceeded()
    {
        config(['entity-requester.limits.max_sorts' => 2]);

        $this->expectException(RequestLimitExceededException::class);
        $this->expectExceptionMessage('Maximum number of sort elements is 2');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('name');
        $entityRequest->addSort('first_name');
        $entityRequest->addSort('email');
        $this->checker()->validate($entityRequest);
    }

    public static function providerInvalidLimit(): array
    {
        return [
            ['10'],
            [-1],
            [1.5],
        ];
    }

    #[DataProvider('providerInvalidLimit')]
    public function test_invalid_limit_config_throws(mixed $limit)
    {
        config(['entity-requester.limits.max_sorts' => $limit]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("config 'entity-requester.limits.max_sorts' must be a non-negative integer or null");

        $this->checker()->validate(new EntityRequest(User::class));
    }

    public function test_validator_checks_limits()
    {
        config(['entity-requester.limits.max_sorts' => 1]);

        $this->expectException(RequestLimitExceededException::class);

        EntityRequestValidator::validate([
            'entity' => 'user',
            'sort' => [['property' => 'name'], ['property' => 'first_name']],
        ]);
    }
}
