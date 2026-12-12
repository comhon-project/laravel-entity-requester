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
use Comhon\EntityRequester\DTOs\EntitySchema;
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
use Comhon\EntityRequester\Exceptions\UnknownMorphEntityException;
use Comhon\EntityRequester\Interfaces\EntitySchemaFactoryInterface;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function providerValidConditionValues(): array
    {
        return [
            ['id', ConditionOperator::Equal, 1],
            ['id', ConditionOperator::Equal, null],
            ['id', ConditionOperator::NotEqual, null],
            ['id', ConditionOperator::In, [1, 2]],
            ['id', ConditionOperator::Equal, '-12'],
            ['id', ConditionOperator::In, ['1', 2]],
            ['score', ConditionOperator::GreaterThan, 1],
            ['score', ConditionOperator::GreaterThan, 1.5],
            ['score', ConditionOperator::Equal, '19.99'],
            ['score', ConditionOperator::In, ['19.99', 2]],
            ['has_consumer_ability', ConditionOperator::Equal, true],
            ['birth_date', ConditionOperator::LessThan, '2024-01-01 00:00:00'],
            ['name', ConditionOperator::Like, 'jo%'],
            ['birth_date', ConditionOperator::Like, '2024-%'],
            ['id', ConditionOperator::NotLike, '1%'],
            ['status', ConditionOperator::Equal, 2],
            ['status', ConditionOperator::In, ['1', 3]],
            ['score', ConditionOperator::Equal, '-1.5e3'],
            ['score', ConditionOperator::Equal, '.5'],
            ['has_consumer_ability', ConditionOperator::Equal, '1'],
            ['has_consumer_ability', ConditionOperator::In, ['0', true]],
            ['favorite_fruits', ConditionOperator::Contains, [null]],
            ['favorite_fruits', ConditionOperator::Contains, null],
            ['favorite_fruits', ConditionOperator::Contains, ['apple', 'orange']],
            ['favorite_fruits', ConditionOperator::Contains, 'apple'],
            ['metadata', ConditionOperator::HasKey, 'label'],
            ['metadata', ConditionOperator::HasNotKey, 'address->city'],
            ['metadata', ConditionOperator::HasKey, 'tags[0]'],
            ['metadata', ConditionOperator::HasKey, 'tags[0]->name'],
        ];
    }

    #[DataProvider('providerValidConditionValues')]
    public function test_valid_condition_value(string $property, ConditionOperator $operator, mixed $value)
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition($property, $operator, $value));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public static function providerInvalidConditionValues(): array
    {
        return [
            ['id', ConditionOperator::Equal, 'abc', 'integer'],
            ['id', ConditionOperator::Equal, '1.5', 'integer'],
            ['id', ConditionOperator::Equal, ' 1', 'integer'],
            ['id', ConditionOperator::Equal, "1\n", 'integer'],
            ['has_consumer_ability', ConditionOperator::Equal, 'true', 'boolean'],
            ['has_consumer_ability', ConditionOperator::Equal, '2', 'boolean'],
            ['score', ConditionOperator::Equal, ' 1.5', 'float'],
            ['score', ConditionOperator::Equal, "1.5\n", 'float'],
            ['score', ConditionOperator::Equal, '0x1A', 'float'],
            ['id', ConditionOperator::Equal, 1.5, 'integer'],
            ['id', ConditionOperator::In, [1, 'abc'], 'integer'],
            ['score', ConditionOperator::Equal, 'abc', 'float'],
            ['has_consumer_ability', ConditionOperator::Equal, 1, 'boolean'],
            ['birth_date', ConditionOperator::Equal, 20240101, 'datetime'],
            ['name', ConditionOperator::Equal, 1, 'string'],
            ['favorite_fruits', ConditionOperator::Contains, 1, 'string'],
            ['id', ConditionOperator::Like, 1, 'string'],
            ['id', ConditionOperator::Equal, '99999999999999999999', 'integer'],
            ['score', ConditionOperator::Equal, '1e999', 'float'],
            ['favorite_fruits', ConditionOperator::NotContains, ['apple', true], 'string'],
        ];
    }

    #[DataProvider('providerInvalidConditionValues')]
    public function test_invalid_condition_value_throws(string $property, ConditionOperator $operator, mixed $value, string $type)
    {
        $this->expectException(InvalidConditionValueException::class);
        $this->expectExceptionMessage("Value of '$property' condition must be of type $type");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition($property, $operator, $value));
        $this->checker()->validate($entityRequest);
    }

    public static function providerNullValueRejected(): array
    {
        return [
            ['id', ConditionOperator::LessThan, null, '<'],
            ['name', ConditionOperator::Like, null, 'like'],
            ['id', ConditionOperator::In, [1, null], 'in'],
            ['id', ConditionOperator::NotIn, [1, null], 'not_in'],
        ];
    }

    #[DataProvider('providerNullValueRejected')]
    public function test_null_value_rejected_throws(string $property, ConditionOperator $operator, mixed $value, string $operatorValue)
    {
        $this->expectException(InvalidConditionNullValueException::class);
        $this->expectExceptionMessage("Condition on '$property' with operator '$operatorValue' does not accept null value");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition($property, $operator, $value));
        $this->checker()->validate($entityRequest);
    }

    public static function providerInvalidKeyPaths(): array
    {
        return [
            ['foo', PropertyNotFoundException::class, "Property 'foo' not found in schema 'user.metadata'"],
            ['address->foo', PropertyNotFoundException::class, "Property 'foo' not found in schema 'user.address'"],
            ['label->foo', NonTraversablePropertyException::class, "Property 'label' is not traversable"],
            ['label[0]', NonTraversablePropertyException::class, "Property 'label' is not traversable"],
            ['address[0]', NonTraversablePropertyException::class, "Property 'address' is not traversable"],
            ['tags->name', NonTraversablePropertyException::class, "Property 'tags' is not traversable"],
            [null, InvalidConditionValueException::class, "Value of 'metadata' condition must be of type json key path"],
            ['a"b', InvalidConditionValueException::class, "Value of 'metadata' condition must be of type json key path"],
        ];
    }

    #[DataProvider('providerInvalidKeyPaths')]
    public function test_invalid_has_key_path_throws(?string $path, string $exception, string $message)
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('metadata', ConditionOperator::HasKey, $path));
        $this->checker()->validate($entityRequest);
    }

    public static function providerConditionOnRelationship(): array
    {
        return [
            [ConditionOperator::Equal, 1, '='],
            [ConditionOperator::In, [1, 2], 'in'],
        ];
    }

    #[DataProvider('providerConditionOnRelationship')]
    public function test_condition_on_relationship_throws(ConditionOperator $operator, mixed $value, string $operatorValue)
    {
        $this->expectException(InvalidOperatorForPropertyTypeException::class);
        $this->expectExceptionMessage("Operator '$operatorValue' is not valid for 'relationship' property type");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('posts', $operator, $value));
        $this->checker()->validate($entityRequest);
    }

    public function test_contains_on_array_of_objects_throws()
    {
        $this->expectException(InvalidOperatorForPropertyTypeException::class);
        $this->expectExceptionMessage("Operator 'contains' is not valid for 'array of objects' property type");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('metadata', EntityConditionOperator::Has, new Condition('tags', ConditionOperator::Contains, 'x')));
        $this->checker()->validate($entityRequest);
    }

    public function test_has_key_on_undescribed_object_throws()
    {
        $schema = new EntitySchema(['id' => 'user', 'properties' => [['id' => 'free', 'type' => 'object']]]);
        $this->app->instance(EntitySchemaFactoryInterface::class, Mockery::mock(EntitySchemaFactoryInterface::class, ['get' => $schema]));

        $this->expectException(NonTraversablePropertyException::class);
        $this->expectExceptionMessage("Property 'free' is not traversable");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('free', ConditionOperator::HasKey, 'theme'));
        $this->checker()->validate($entityRequest);
    }

    public function test_custom_property_type_accepts_like_and_any_value()
    {
        $schema = new EntitySchema(['id' => 'user', 'properties' => [['id' => 'email', 'type' => 'citext']]]);
        $this->app->instance(EntitySchemaFactoryInterface::class, Mockery::mock(EntitySchemaFactoryInterface::class, ['get' => $schema]));

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter((new Group(GroupOperator::And))
            ->add(new Condition('email', ConditionOperator::Ilike, '%gmail%'))
            ->add(new Condition('email', ConditionOperator::Equal, 1)));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
    }

    public static function providerInvalidEnumValues(): array
    {
        return [
            ['status', ConditionOperator::Equal, 4, 'status'],
            ['status', ConditionOperator::GreaterThan, 0, 'status'],
            ['status', ConditionOperator::In, [1, '4'], 'status'],
            ['favorite_fruits', ConditionOperator::Contains, ['apple', 'Apple'], 'fruit'],
        ];
    }

    #[DataProvider('providerInvalidEnumValues')]
    public function test_invalid_enum_value_throws(string $property, ConditionOperator $operator, mixed $value, string $enum)
    {
        $this->expectException(InvalidConditionEnumValueException::class);
        $this->expectExceptionMessage("Value of '$property' condition must be a case of enum '$enum'");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition($property, $operator, $value));
        $this->checker()->validate($entityRequest);
    }

    private function mockJsonSchema(): void
    {
        $schemas = [
            User::class => new EntitySchema(['id' => 'user', 'properties' => [
                ['id' => 'data', 'type' => 'object', 'entity' => 'user.data'],
                ['id' => 'ids', 'type' => 'array', 'items' => ['type' => 'integer']],
            ]]),
            'user.data' => new EntitySchema(['id' => 'user.data', 'properties' => [['id' => 'count', 'type' => 'integer']]]),
        ];
        $factory = Mockery::mock(EntitySchemaFactoryInterface::class);
        $factory->shouldReceive('get')->andReturnUsing(fn (string $id) => $schemas[$id]);
        $this->app->instance(EntitySchemaFactoryInterface::class, $factory);
    }

    public function test_numeric_string_inside_object_throws()
    {
        $this->mockJsonSchema();

        $this->expectException(InvalidConditionValueException::class);
        $this->expectExceptionMessage("Value of 'count' condition must be of type integer");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('data', EntityConditionOperator::Has, new Condition('count', ConditionOperator::Equal, '2')));
        $this->checker()->validate($entityRequest);
    }

    public function test_numeric_string_in_integer_array_contains_throws()
    {
        $this->mockJsonSchema();

        $this->expectException(InvalidConditionValueException::class);
        $this->expectExceptionMessage("Value of 'ids' condition must be of type integer");

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Condition('ids', ConditionOperator::Contains, [1, '2']));
        $this->checker()->validate($entityRequest);
    }

    public function test_integer_inside_object()
    {
        $this->mockJsonSchema();

        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new EntityCondition('data', EntityConditionOperator::Has, new Condition('count', ConditionOperator::Equal, 2)));
        $this->checker()->validate($entityRequest);
        $this->assertTrue(true);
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
