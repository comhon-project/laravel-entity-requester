<?php

namespace Tests\Feature\Feature;

use App\Models\User;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\EntityRequest\Importer;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Enums\OrderDirection;
use Comhon\EntityRequester\Exceptions\MalformedValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Models\PgsqlUser;
use Tests\Models\SqliteUser;
use Tests\TestCase;

class EntityRequestTest extends TestCase
{
    public function test_instantiate_entity_request_only_model()
    {
        $entityRequest = app(Importer::class)->import(['entity' => 'user']);

        $this->assertEquals(User::class, $entityRequest->getModelClass());
    }

    public function test_instantiate_entity_request_redundant_model_class()
    {
        $entityRequest = new EntityRequest(User::class);

        $this->assertEquals(User::class, $entityRequest->getModelClass());
    }

    public function test_instantiate_entity_request_redundant_model()
    {
        $entityRequest = app(Importer::class)->import(['entity' => 'user'], User::class);

        $this->assertEquals(User::class, $entityRequest->getModelClass());
    }

    public function test_instantiate_entity_request_mismatch_model()
    {
        $this->expectExceptionMessage('entity and model class mismatch');
        app(Importer::class)->import(['entity' => 'visible'], User::class);
    }

    public function test_instantiate_entity_request_missing_model()
    {
        $this->expectExceptionMessage("Property 'entity' is required");
        app(Importer::class)->import([]);
    }

    public function test_instantiate_entity_request_invalid_model()
    {
        $this->expectExceptionMessage("Property 'entity' must be of type entity name");
        app(Importer::class)->import(['entity' => 'foo']);
    }

    public function test_instantiate_entity_request_invalid_model_class()
    {
        $this->expectExceptionMessage("model class must be instance of Illuminate\Database\Eloquent\Model");
        new EntityRequest('foo');
    }

    public function test_instantiate_entity_request_invalid_model_type()
    {
        $this->expectExceptionMessage("Property 'entity' must be of type string");
        app(Importer::class)->import(['entity' => 123]);
    }

    public function test_instantiate_entity_request_valid()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => 'or',
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => '>',
                        'property' => 'foo',
                        'value' => 12,
                    ],
                    [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                    [
                        'type' => 'scope',
                        'name' => 'validated',
                        'parameters' => ['foo'],
                    ],
                    [
                        'type' => 'group',
                        'operator' => 'and',
                        'filters' => [],
                    ],
                    [
                        'type' => 'entity_condition',
                        'operator' => 'Has',
                        'property' => 'foo',
                    ],
                    [
                        'type' => 'entity_condition',
                        'operator' => 'Has',
                        'property' => 'foo',
                        'filter' => [
                            'type' => 'condition',
                            'operator' => '=',
                            'property' => 'foo',
                            'value' => 13,
                        ],
                    ],
                ],
            ],
            'sort' => [
                [
                    'property' => 'foo.bar',
                    'order' => 'desc',
                    'filter' => [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'foo',
                        'value' => 123,
                    ],
                ],
                [
                    'property' => 'foo.bar',
                ],
            ],
        ]);

        /** @var Group $filter */
        $filter = $entityRequest->getFilter();
        $this->assertInstanceOf(Group::class, $filter);
        $this->assertEquals(GroupOperator::Or, $filter->getOperator());
        $this->assertCount(6, $filter->getConditions());

        /** @var Condition $condition */
        $condition = $filter->getConditions()[0];
        $this->assertInstanceOf(Condition::class, $condition);
        $this->assertEquals(ConditionOperator::GreaterThan, $condition->getOperator());
        $this->assertEquals('foo', $condition->getProperty());
        $this->assertEquals(12, $condition->getValue());

        /** @var Scope $scope */
        $scope = $filter->getConditions()[2];
        $this->assertInstanceOf(Scope::class, $scope);
        $this->assertEquals('validated', $scope->getName());
        $this->assertEquals(['foo'], $scope->getParameters());

        /** @var EntityCondition $relationshipCondition */
        $relationshipCondition = $filter->getConditions()[5];
        $this->assertInstanceOf(EntityCondition::class, $relationshipCondition);
        $this->assertEquals(EntityConditionOperator::Has, $relationshipCondition->getOperator());
        $this->assertEquals('foo', $relationshipCondition->getProperty());

        /** @var Condition $condition */
        $condition = $relationshipCondition->getFilter();
        $this->assertInstanceOf(Condition::class, $condition);
        $this->assertEquals(13, $condition->getValue());

        $sort = $entityRequest->getSort();
        $this->assertCount(2, $sort);
        $this->assertEquals('foo.bar', $sort[0]['property']);
        $this->assertEquals(OrderDirection::Desc, $sort[0]['order']);
        $this->assertInstanceOf(Condition::class, $sort[0]['filter']);
        $this->assertEquals(123, $sort[0]['filter']->getValue());
    }

    #[DataProvider('provider_build_entity_request_invalid')]
    public function test_instantiate_entity_request_invalid($data, $error)
    {
        $isConditionOperatorError = $error == "Property 'filter.operator' must use one of [=, <>, <, <=, >, >=, in, not_in, like, not_like, contains, not_contains, has_key, has_not_key] operators";
        if ($isConditionOperatorError && config('database.default') == 'pgsql') {
            $error = str_replace(', contains,', ', ilike, not_ilike, contains,', $error);
        }

        $this->expectExceptionMessage($error);
        app(Importer::class)->import([
            'entity' => 'user',
            ...$data,
        ]);
    }

    public static function provider_build_entity_request_invalid()
    {
        return [
            [
                ['filter' => 'foo'],
                "Property 'filter' must be of type array",
            ],
            [
                ['filter' => []],
                "Property 'filter.type' is required",
            ],
            [
                ['filter' => ['type' => 'foo']],
                "Property 'filter.type' must be one of [condition, group, entity_condition, scope]",
            ],
            [
                ['filter' => ['type' => 'group']],
                "Property 'filter.operator' is required",
            ],
            [
                ['filter' => ['type' => 'group', 'operator' => 'foo']],
                "Property 'filter.operator' must be one of [or, and]",
            ],
            [
                ['filter' => ['type' => 'group', 'operator' => ['foo']]],
                "Property 'filter.operator' must be one of [or, and]",
            ],
            [
                ['filter' => ['type' => 'group', 'operator' => 'or', 'filters' => 'foo']],
                "Property 'filter.filters' must be of type array",
            ],
            [
                ['filter' => ['type' => 'group', 'operator' => 'or', 'filters' => [
                    ['type' => 'group'],
                ]]],
                "Property 'filter.filters.0.operator' is required",
            ],
            [
                ['filter' => ['type' => 'group', 'operator' => 'or', 'filters' => [
                    ['type' => 'group', 'operator' => 'or'],
                    ['operator' => 'or'],
                ]]],
                "Property 'filter.filters.1.type' is required",
            ],
            [
                ['filter' => ['type' => 'condition']],
                "Property 'filter.property' is required",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 123]],
                "Property 'filter.property' must be of type string",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo']],
                "Property 'filter.value' is required",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'foo']],
                "Property 'filter.operator' must use one of [=, <>, <, <=, >, >=, in, not_in, like, not_like, contains, not_contains, has_key, has_not_key] operators",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => ['foo']]],
                "Property 'filter.operator' must use one of [=, <>, <, <=, >, >=, in, not_in, like, not_like, contains, not_contains, has_key, has_not_key] operators",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'in', 'value' => 123]],
                "Property 'filter.value' must be of type array",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'not_in', 'value' => 'foo']],
                "Property 'filter.value' must be of type array",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => '=', 'value' => [1, 2]]],
                "Property 'filter.value' must be of type scalar",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => '<>', 'value' => ['a']]],
                "Property 'filter.value' must be of type scalar",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'like', 'value' => [1]]],
                "Property 'filter.value' must be of type scalar",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'in', 'value' => [1, [2]]]],
                "Property 'filter.value' must be of type array of scalars",
            ],
            [
                ['filter' => ['type' => 'condition', 'property' => 'foo', 'operator' => 'contains', 'value' => [[1]]]],
                "Property 'filter.value' must be of type array of scalars",
            ],
            [
                ['filter' => ['type' => 'scope']],
                "Property 'filter.name' is required",
            ],
            [
                ['filter' => ['type' => 'scope', 'name' => 123]],
                "Property 'filter.name' must be of type string",
            ],
            [
                ['filter' => ['type' => 'scope', 'name' => 'foo', 'parameters' => 'foo']],
                "Property 'filter.parameters' must be of type array",
            ],
            [
                ['filter' => ['type' => 'scope', 'name' => 'foo', 'parameters' => ['foo' => 'foo']]],
                "Property 'filter.parameters' must be of type array list",
            ],
            [
                ['filter' => ['type' => 'entity_condition']],
                "Property 'filter.property' is required",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 123]],
                "Property 'filter.property' must be of type string",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo']],
                "filter.operator' is required",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'foo']],
                "Property 'filter.operator' must be one of [has, has_not]",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => ['foo']]],
                "Property 'filter.operator' must be one of [has, has_not]",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'has', 'filter' => 'foo']],
                "Property 'filter.filter' must be of type array",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'has', 'count_operator' => 'foo']],
                "filter.count_operator' must be one of [=, <>, <, <=, >, >=]",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'has', 'count_operator' => ['foo']]],
                "filter.count_operator' must be one of [=, <>, <, <=, >, >=]",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'has', 'count' => 'foo']],
                "Property 'filter.count' must be of type integer greater than 0",
            ],
            [
                ['filter' => ['type' => 'entity_condition', 'property' => 'foo', 'operator' => 'has', 'count' => 0]],
                "Property 'filter.count' must be of type integer greater than 0",
            ],
            [
                ['sort' => 'foo'],
                "Property 'sort' must be of type array",
            ],
            [
                ['sort' => ['foo']],
                "Property 'sort.0' must be of type array",
            ],
            [
                ['sort' => [[]]],
                "Property 'sort.0.property' is required",
            ],
            [
                ['sort' => [['property' => 123]]],
                "Property 'sort.0.property' must be of type string",
            ],
            [
                ['sort' => [['property' => 'foo', 'order' => 123]]],
                "Property 'sort.0.order' must be one of [asc, desc]",
            ],
            [
                ['sort' => [['property' => 'foo', 'order' => 'foo']]],
                "Property 'sort.0.order' must be one of [asc, desc]",
            ],
            [
                ['sort' => [['property' => 'foo'], []]],
                "Property 'sort.1.property' is required",
            ],
            [
                ['sort' => [['property' => 'foo', 'filter' => 'foo']]],
                "Property 'sort.0.filter' must be of type array",
            ],
            [
                ['sort' => [['property' => 'foo', 'filter' => []]]],
                "Property 'sort.0.filter.type' is required",
            ],
            [
                ['sort' => [['property' => 'friends.id', 'aggregation' => ['foo']]]],
                "Property 'sort.0.aggregation' must be one of [count, sum, avg, min, max]",
            ],
            [
                ['sort' => [['property' => 'friends.id', 'aggregation' => 'foo']]],
                "Property 'sort.0.aggregation' must be one of [count, sum, avg, min, max]",
            ],
        ];
    }

    public function test_instantiate_entity_request_contains_scalar_value()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'user',
            'filter' => [
                'type' => 'condition',
                'operator' => 'contains',
                'property' => 'foo',
                'value' => 'apple',
            ],
        ]);

        $filter = $entityRequest->getFilter();
        $this->assertInstanceOf(Condition::class, $filter);
        $this->assertEquals(ConditionOperator::Contains, $filter->getOperator());
        $this->assertEquals('apple', $filter->getValue());
    }

    public function test_instantiate_entity_request_contains_array_value()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'user',
            'filter' => [
                'type' => 'condition',
                'operator' => 'contains',
                'property' => 'foo',
                'value' => ['apple', 'banana'],
            ],
        ]);

        $filter = $entityRequest->getFilter();
        $this->assertInstanceOf(Condition::class, $filter);
        $this->assertEquals(ConditionOperator::Contains, $filter->getOperator());
        $this->assertEquals(['apple', 'banana'], $filter->getValue());
    }

    #[DataProvider('providerBoolean')]
    public function test_add_filter_abstract_condition(bool $and)
    {
        $entityRequest = new EntityRequest(User::class);

        $condition = new Condition('foo', ConditionOperator::Equal, 'bar');
        $entityRequest->addFilter($condition, $and);
        $this->assertInstanceOf(Group::class, $entityRequest->getFilter());

        /** @var Group $group */
        $group = $entityRequest->getFilter();
        $this->assertEquals($and ? GroupOperator::And : GroupOperator::Or, $group->getOperator());
        $this->assertCount(1, $group->getConditions());
        $this->assertTrue($condition === $group->getConditions()[0]);
    }

    #[DataProvider('providerBoolean')]
    public function test_add_filter_array(bool $and)
    {
        $entityRequest = new EntityRequest(User::class);

        $conditions = [
            new Condition('foo', ConditionOperator::Equal, 'bar'),
            new Condition('foo', ConditionOperator::Equal, 'baz'),
        ];
        $entityRequest->addFilter($conditions, $and);
        $this->assertInstanceOf(Group::class, $entityRequest->getFilter());

        /** @var Group $group */
        $group = $entityRequest->getFilter();
        $this->assertEquals($and ? GroupOperator::And : GroupOperator::Or, $group->getOperator());
        $this->assertCount(2, $group->getConditions());
    }

    public function test_add_filter_same_operator()
    {
        $entityRequest = new EntityRequest(User::class);

        $groupOr = new Group(GroupOperator::Or);
        $groupOr->add(new Condition('foo', ConditionOperator::Equal, 'bar'));
        $groupOr->add(new Condition('foo', ConditionOperator::Equal, 'baz'));
        $entityRequest->setFilter($groupOr);

        $condition = new Condition('foo', ConditionOperator::Equal, 'barbaz');
        $entityRequest->addFilter($condition, false);
        $this->assertInstanceOf(Group::class, $entityRequest->getFilter());

        $this->assertTrue($groupOr === $entityRequest->getFilter());
        $this->assertCount(3, $groupOr->getConditions());
    }

    public function test_add_filter_different_operator()
    {
        $entityRequest = new EntityRequest(User::class);

        $groupOr = new Group(GroupOperator::Or);
        $groupOr->add(new Condition('foo', ConditionOperator::Equal, 'bar'));
        $groupOr->add(new Condition('foo', ConditionOperator::Equal, 'baz'));
        $entityRequest->setFilter($groupOr);

        $condition = new Condition('foo', ConditionOperator::Equal, 'barbaz');
        $entityRequest->addFilter($condition, true);
        $this->assertInstanceOf(Group::class, $entityRequest->getFilter());

        /** @var Group $groupAnd */
        $groupAnd = $entityRequest->getFilter();
        $this->assertEquals(GroupOperator::And, $groupAnd->getOperator());
        $this->assertCount(2, $groupAnd->getConditions());
        $this->assertTrue($groupOr === $groupAnd->getConditions()[0]);
        $this->assertTrue($condition === $groupAnd->getConditions()[1]);
    }

    public function test_add_filter_empty_array()
    {
        $entityRequest = new EntityRequest(User::class);

        $entityRequest->addFilter([]);
        $this->assertNull($entityRequest->getFilter());
    }

    public function test_add_filter_array_invalid()
    {
        $entityRequest = new EntityRequest(User::class);

        $this->expectExceptionMessage('each filters element must be instance of AbstractCondition');
        $entityRequest->addFilter(['foo']);
    }

    public function test_add_sort()
    {
        $entityRequest = new EntityRequest(User::class);

        $entityRequest->addSort('foo');
        $entityRequest->addSort('bar', OrderDirection::Desc);

        $this->assertEquals([
            ['property' => 'foo', 'order' => OrderDirection::Asc, 'filter' => null, 'aggregation' => null],
            ['property' => 'bar', 'order' => OrderDirection::Desc, 'filter' => null, 'aggregation' => null],
        ], $entityRequest->getSort());
    }

    public function test_instantiate_morph_condition_with_entities()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => ['user'],
            ],
        ]);

        $filter = $entityRequest->getFilter();
        $this->assertInstanceOf(MorphCondition::class, $filter);
        $this->assertEquals(EntityConditionOperator::Has, $filter->getOperator());
        $this->assertEquals('buyer', $filter->getProperty());
        $this->assertEquals(['user'], $filter->getEntities());
    }

    public function test_instantiate_morph_condition_with_entities_and_filter()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => ['user'],
                'filter' => [
                    'type' => 'condition',
                    'operator' => '=',
                    'property' => 'email',
                    'value' => 'john@example.com',
                ],
            ],
        ]);

        $filter = $entityRequest->getFilter();
        $this->assertInstanceOf(MorphCondition::class, $filter);
        $this->assertInstanceOf(Condition::class, $filter->getFilter());
    }

    public function test_instantiate_entity_condition_with_empty_entities()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => [],
            ],
        ]);

        $this->assertInstanceOf(EntityCondition::class, $entityRequest->getFilter());
        $this->assertNotInstanceOf(MorphCondition::class, $entityRequest->getFilter());
    }

    public function test_instantiate_entity_condition_without_entities()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
            ],
        ]);

        $this->assertInstanceOf(EntityCondition::class, $entityRequest->getFilter());
        $this->assertNotInstanceOf(MorphCondition::class, $entityRequest->getFilter());
    }

    public static function providerListOperators(): array
    {
        return [
            ['in'],
            ['not_in'],
            ['contains'],
            ['not_contains'],
        ];
    }

    #[DataProvider('providerListOperators')]
    public function test_instantiate_list_condition_with_non_sequential_keys_throws(string $operator)
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'filter.value' must be of type array list");
        app(Importer::class)->import([
            'entity' => 'user',
            'filter' => [
                'type' => 'condition',
                'operator' => $operator,
                'property' => 'id',
                'value' => [1 => 1, 3 => 2],
            ],
        ]);
    }

    public static function providerInvalidInputs(): array
    {
        $condition = ['type' => 'condition', 'property' => 'name'];

        return [
            [[...$condition, 'value' => "\xff"], 'filter.value', 'utf-8 string'],
            [[...$condition, 'operator' => 'in', 'value' => ['apple', "\xff"]], 'filter.value.1', 'utf-8 string'],
            [[...$condition, 'operator' => 'contains', 'value' => ['apple', "\xff"]], 'filter.value.1', 'utf-8 string'],
            [[...$condition, 'operator' => 'contains', 'value' => "\xff"], 'filter.value', 'utf-8 string'],
            [[...$condition, 'value' => "a\0b"], 'filter.value', 'string without null character'],
            [[...$condition, 'operator' => 'contains', 'value' => ['apple', "a\0b"]], 'filter.value.1', 'string without null character'],
            [[...$condition, 'value' => INF], 'filter.value', 'finite number'],
            [[...$condition, 'operator' => 'contains', 'value' => [1, NAN]], 'filter.value.1', 'finite number'],
            [['type' => 'condition', 'property' => "\xff", 'value' => 1], 'filter.property', 'utf-8 string'],
            [[...$condition, 'value' => 1, "\xff" => 1], 'filter', 'array with utf-8 keys'],
            [['type' => 'scope', 'name' => 'foo', 'parameters' => ["\xff"]], 'filter.parameters.0', 'utf-8 string'],
            [['type' => 'scope', 'name' => 'foo', 'parameters' => [1, [INF]]], 'filter.parameters.1.0', 'finite number'],
            [['type' => 'scope', 'name' => 'foo', 'parameters' => [["\xff" => 1]]], 'filter.parameters.0', 'array with utf-8 keys'],
            [['type' => 'entity_condition', 'operator' => 'has', 'property' => 'purchases', 'entities' => ["\xff"]], 'filter.entities.0', 'utf-8 string'],
        ];
    }

    #[DataProvider('providerInvalidInputs')]
    public function test_instantiate_with_invalid_input_throws(array $filter, string $path, string $type)
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property '$path' must be of type $type");
        app(Importer::class)->import(['entity' => 'user', 'filter' => $filter]);
    }

    public function test_instantiate_group_with_non_list_filters_throws()
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'filter.filters' must be of type array list");
        app(Importer::class)->import([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => 'and',
                'filters' => ['a' => ['type' => 'condition', 'property' => 'name', 'value' => 'john']],
            ],
        ]);
    }

    public function test_instantiate_with_non_list_sort_throws()
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'sort' must be of type array list");
        app(Importer::class)->import(['entity' => 'user', 'sort' => ['a' => ['property' => 'name']]]);
    }

    public static function providerInvalidKeyPaths(): array
    {
        return [[null], [1], [''], ['a"b'], ['1'], ['1a'], ['a->'], ['->a'], ['a->->b'], ['a[0][1]'], ['a[x]'], ['a[01]'], ['a[1234567890]'], ['a b'], ['a.b']];
    }

    #[DataProvider('providerInvalidKeyPaths')]
    public function test_instantiate_has_key_with_invalid_path_throws(mixed $path)
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'filter.value' must be of type json key path");
        app(Importer::class)->import([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => 'has_key', 'property' => 'metadata', 'value' => $path],
        ]);
    }

    public static function providerValidKeyPaths(): array
    {
        return [['label'], ['_a1'], ['address->city'], ['tags[0]'], ['tags[12]->name'], ['tags[999999999]']];
    }

    #[DataProvider('providerValidKeyPaths')]
    public function test_instantiate_has_key_with_valid_path(string $path)
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => 'has_not_key', 'property' => 'metadata', 'value' => $path],
        ]);
        $this->assertEquals($path, $entityRequest->getFilter()->getValue());
    }

    public function test_instantiate_with_invalid_sort_property_throws()
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'sort.0.property' must be of type utf-8 string");
        app(Importer::class)->import(['entity' => 'user', 'sort' => [['property' => "\xff"]]]);
    }

    public function test_instantiate_morph_condition_invalid_entities_not_array()
    {
        $this->expectExceptionMessage('must be of type non-empty array of strings');
        app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => 'user',
            ],
        ]);
    }

    public function test_instantiate_morph_condition_invalid_entities_not_strings()
    {
        $this->expectException(MalformedValueException::class);
        $this->expectExceptionMessage("Property 'filter.entities' must be of type non-empty array of strings");
        app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => [123],
            ],
        ]);
    }

    public function test_instantiate_morph_condition_duplicated_entities_are_removed()
    {
        $entityRequest = app(Importer::class)->import([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'buyer',
                'entities' => ['user', 'post', 'user'],
            ],
        ]);

        $this->assertEquals(['user', 'post'], $entityRequest->getFilter()->getEntities());
    }

    public function test_import_ilike_uses_model_connection_driver()
    {
        config(['database.default' => 'mysql']);

        $entityRequest = app(Importer::class)->import([
            'filter' => ['type' => 'condition', 'property' => 'email', 'operator' => 'ilike', 'value' => 'gmail'],
        ], PgsqlUser::class);

        $this->assertEquals(ConditionOperator::Ilike, $entityRequest->getFilter()->getOperator());
    }

    public function test_import_ilike_rejected_on_non_pgsql_model_connection()
    {
        config(['database.default' => 'pgsql']);

        $this->expectExceptionMessage("Property 'filter.operator' must use one of [=, <>, <, <=, >, >=, in, not_in, like, not_like, contains, not_contains, has_key, has_not_key] operators");
        app(Importer::class)->import([
            'filter' => ['type' => 'condition', 'property' => 'email', 'operator' => 'ilike', 'value' => 'gmail'],
        ], SqliteUser::class);
    }
}
