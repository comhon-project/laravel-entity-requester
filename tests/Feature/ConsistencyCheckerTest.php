<?php

namespace Tests\Feature\Feature;

use App\Enums\Fruit;
use App\Models\Post;
use App\Models\Purchase;
use App\Models\User;
use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\EntityRequest\ConsistencyChecker;
use Comhon\EntityRequester\Enums\AggregationFunction;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Enums\MathOperator;
use Comhon\EntityRequester\Enums\OrderDirection;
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
use Comhon\EntityRequester\Exceptions\UnknownMorphEntityException;
use InvalidArgumentException;
use Tests\TestCase;

class ConsistencyCheckerTest extends TestCase
{
    private function checker(): ConsistencyChecker
    {
        return app(ConsistencyChecker::class);
    }

    public function test_valid_condition()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('email', ConditionOperator::Equal, 'john@example.com'));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_valid_scope()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('foo', ['bar', 123.321, Fruit::Apple->value]));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_valid_scope_without_parameters()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('validated'));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_valid_morph_condition()
    {
        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->setFilter(new MorphCondition(
            'buyer',
            EntityConditionOperator::Has,
            ['user'],
            new Condition('email', ConditionOperator::Equal, 'john@example.com'),
        ));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_valid_entity_condition_relationship()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'posts',
            EntityConditionOperator::Has,
            new Condition('name', ConditionOperator::Equal, 'test'),
        ));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_valid_group()
    {
        $entityRequest = new EntityRequest(User::class);
        $group = new Group(GroupOperator::And);
        $group->add(new Condition('email', ConditionOperator::Equal, 'john@example.com'));
        $group->add(new Scope('validated'));
        $entityRequest->setFilter($group);
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_scalar_operator_on_array_property_throws()
    {
        $this->expectException(InvalidOperatorForPropertyTypeException::class);
        $this->expectExceptionMessage("Operator '=' is not valid for 'array' property type, must be one of [contains, not_contains]");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('favorite_fruits', ConditionOperator::Equal, 'apple'));
        $this->checker()->validate($entityRequest);
    }

    public function test_contains_on_non_array_property_throws()
    {
        $this->expectException(InvalidOperatorForPropertyTypeException::class);
        $this->expectExceptionMessage("Operator 'contains' is not valid for 'string' property type");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('name', ConditionOperator::Contains, 'john'));
        $this->checker()->validate($entityRequest);
    }

    public function test_object_type_invalid_operator()
    {
        $this->expectException(InvalidOperatorForPropertyTypeException::class);
        $this->expectExceptionMessage("Operator '=' is not valid for 'object' property type, must be one of [has_key, has_not_key]");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('metadata', ConditionOperator::Equal, 'test'));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_on_morph_to_without_filter()
    {
        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->setFilter(new EntityCondition('buyer', EntityConditionOperator::Has));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_entity_condition_on_morph_to_with_filter_throws()
    {
        $this->expectException(MorphEntitiesRequiredException::class);

        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->setFilter(new EntityCondition(
            'buyer',
            EntityConditionOperator::Has,
            new Condition('email', ConditionOperator::Equal, 'john@example.com'),
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_unknown_morph_entity_throws()
    {
        $this->expectException(UnknownMorphEntityException::class);
        $this->expectExceptionMessage("'nonexistent'");

        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->setFilter(new MorphCondition(
            'buyer',
            EntityConditionOperator::Has,
            ['nonexistent'],
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_unknown_scope_throws()
    {
        $this->expectException(NotScopableException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('nonexistent'));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_invalid_parameter_type_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('age', ['not_an_int']));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_invalid_enum_value_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('foo', ['bar', 123.321, 'invalid_fruit']));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_nullable_parameter_accepts_null()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('carbon', [null]));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_scope_non_nullable_parameter_rejects_null()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('dateTime', [null]));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_inside_object_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage('Scopes are not supported inside non-relationship entity conditions');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'metadata',
            EntityConditionOperator::Has,
            new Scope('validated'),
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_morph_inside_object_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage('MorphCondition is not supported inside non-relationship entity conditions');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'metadata',
            EntityConditionOperator::Has,
            new MorphCondition('buyer', EntityConditionOperator::Has, ['user']),
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_on_scalar_property_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage("Property 'email' does not support entity condition filtering");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('email', EntityConditionOperator::Has));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_has_not_with_filter_on_object_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage("Operator 'has_not' with filter is not supported on non-relationship property 'metadata'");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'metadata',
            EntityConditionOperator::HasNot,
            new Condition('label', ConditionOperator::Equal, 'test'),
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_count_on_object_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage("Options 'count_operator' and 'count' are not supported on non-relationship property 'metadata'");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition(
            'metadata',
            EntityConditionOperator::Has,
            null,
            MathOperator::GreaterThanOrEqual,
            2,
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_morph_condition_on_non_morph_to_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage("Property 'posts' is not a morph_to relationship");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new MorphCondition(
            'posts',
            EntityConditionOperator::Has,
            ['post'],
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_condition_unknown_property_throws()
    {
        $this->expectException(PropertyNotFoundException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('nonexistent', ConditionOperator::Equal, 'test'));
        $this->checker()->validate($entityRequest);
    }

    public function test_entity_condition_unknown_property_throws()
    {
        $this->expectException(PropertyNotFoundException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('nonexistent', EntityConditionOperator::Has));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_too_many_parameters_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('validated', ['extra']));
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_unknown_property_throws()
    {
        $this->expectException(PropertyNotFoundException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('nonexistent');
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_non_traversable_property_throws()
    {
        $this->expectException(NonTraversablePropertyException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('email.something');
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_to_many_without_aggregation_throws()
    {
        $this->expectException(InvalidToManySortException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.name');
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_through_morph_to_throws()
    {
        $this->expectException(NonTraversablePropertyException::class);
        $this->expectExceptionMessage("Property 'buyer' is not traversable");

        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->addSort('buyer.email');
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_unknown_intermediate_property_throws()
    {
        $this->expectException(PropertyNotFoundException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.unknown.foo', OrderDirection::Asc, null, AggregationFunction::Min);
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_with_valid_filter()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort(
            'posts.name',
            OrderDirection::Asc,
            new Condition('name', ConditionOperator::Equal, 'test'),
            AggregationFunction::Min,
        );
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public function test_morph_condition_unknown_property_throws()
    {
        $this->expectException(PropertyNotFoundException::class);

        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->setFilter(new MorphCondition(
            'nonexistent',
            EntityConditionOperator::Has,
            ['user'],
        ));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_missing_parameter_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('foo', ['bar']));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_boolean_parameter_wrong_type_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('bool', ['not_a_bool']));
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_datetime_parameter_wrong_type_throws()
    {
        $this->expectException(InvalidScopeParametersException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('dateTime', [123]));
        $this->checker()->validate($entityRequest);
    }

    public function test_multiple_to_many_unsafe_aggregations_are_allowed()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts.name', OrderDirection::Asc, null, AggregationFunction::Count);
        $entityRequest->addSort('friends.email', OrderDirection::Asc, null, AggregationFunction::Sum);
        $this->checker()->validate($entityRequest);

        $this->assertTrue(true);
    }

    public function test_count_sort_without_property()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts', OrderDirection::Asc, null, AggregationFunction::Count);
        $this->checker()->validate($entityRequest);

        $this->assertTrue(true);
    }

    public function test_sort_without_property_and_other_aggregation_throws()
    {
        $this->expectException(InvalidRelationshipSortException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts', OrderDirection::Asc, null, AggregationFunction::Sum);
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_without_property_and_aggregation_throws()
    {
        $this->expectException(InvalidRelationshipSortException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('posts', OrderDirection::Asc);
        $this->checker()->validate($entityRequest);
    }

    public function test_sort_without_property_filter_is_validated_on_related_schema()
    {
        $this->expectException(PropertyNotFoundException::class);
        $this->expectExceptionMessage("Property 'email' not found in schema 'post'");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort(
            'posts',
            OrderDirection::Asc,
            new Condition('email', ConditionOperator::Equal, 'foo'),
            AggregationFunction::Count,
        );
        $this->checker()->validate($entityRequest);
    }

    public function test_count_sort_on_morph_to_throws()
    {
        $this->expectException(NonTraversablePropertyException::class);

        $entityRequest = new EntityRequest(Purchase::class);
        $entityRequest->addSort('buyer', OrderDirection::Asc, null, AggregationFunction::Count);
        $this->checker()->validate($entityRequest);
    }

    public function test_scope_in_sort_filter_inside_object_throws()
    {
        $this->expectException(InvalidEntityConditionException::class);
        $this->expectExceptionMessage('Scopes are not supported inside non-relationship entity conditions');

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('friends.metadata.label', OrderDirection::Asc, new Scope('validated'), AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_filter_on_sort_without_relationship_throws()
    {
        $this->expectException(InvalidSortOptionException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('metadata.label', OrderDirection::Asc, new Condition('label', ConditionOperator::NotEqual, 'z'));
        $this->checker()->validate($entityRequest);
    }

    public function test_aggregation_on_sort_without_relationship_throws()
    {
        $this->expectException(InvalidSortOptionException::class);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->addSort('email', OrderDirection::Asc, null, AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_aggregation_on_to_one_sort_throws()
    {
        $this->expectException(InvalidToOneSortException::class);

        $entityRequest = new EntityRequest(Post::class);
        $entityRequest->addSort('owner.email', OrderDirection::Asc, null, AggregationFunction::Max);
        $this->checker()->validate($entityRequest);
    }

    public function test_unsupported_condition_class_throws()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new class extends AbstractCondition {});

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported condition class');
        $this->checker()->validate($entityRequest);
    }
}
