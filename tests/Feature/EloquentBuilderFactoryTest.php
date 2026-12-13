<?php

namespace Tests\Feature\Feature;

use App\Enums\Fruit;
use App\Enums\NotBacked;
use App\Models\Purchase;
use App\Models\User;
use Comhon\EntityRequester\Database\AliasCounter;
use Comhon\EntityRequester\DTOs\AbstractCondition;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\DTOs\Group;
use Comhon\EntityRequester\DTOs\MorphCondition;
use Comhon\EntityRequester\DTOs\Scope;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Enums\GroupOperator;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;
use Illuminate\Database\Eloquent\Attributes\Scope as EloquentScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Models\PgsqlUser;
use Tests\TestCase;

class EloquentBuilderFactoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AliasCounter::reset();
    }

    public function test_build_entity_request_only_class_name()
    {
        $query = EloquentBuilderFactory::fromInputs([], User::class);

        $rawSql = $this->getRawSqlAccordingDriver('select * from "users" order by "id" asc');
        $this->assertEquals($rawSql, $query->toRawSql());
    }

    public function test_build_entity_request_only_model()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
        ]);

        $rawSql = $this->getRawSqlAccordingDriver('select * from "users" order by "id" asc');
        $this->assertEquals($rawSql, $query->toRawSql($rawSql));
    }

    public function test_build_entity_request_default_sort_by_model_key()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
        ]);

        $rawSql = $this->getRawSqlAccordingDriver('select * from "posts" order by "id" asc');
        $this->assertEquals($rawSql, $query->toRawSql());
    }

    public function test_build_entity_request_invalid_scope()
    {
        $this->expectException(\ArgumentCountError::class);
        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'scope',
                'name' => 'foo',
            ],
        ]);
    }

    public function test_build_entity_request_invalid_scope_parameter()
    {
        $this->expectException(\TypeError::class);
        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'scope',
                'name' => 'foo',
                'parameters' => [[], 123.321, Fruit::Apple->value],
            ],
        ]);
    }

    #[DataProvider('providerBoolean')]
    public function test_build_entity_request_ilike_supported(bool $not)
    {
        $operator = $not ? ConditionOperator::NotIlike : ConditionOperator::Ilike;
        $entityRequest = new EntityRequest(PgsqlUser::class);
        $entityRequest->setFilter(new Condition('email', $operator, 'gmail'));

        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $sqlOperator = $not ? 'not ilike' : 'ilike';
        $sql = 'select * from "pgsql_users" where "pgsql_users"."email"::text '.$sqlOperator.' ? order by "id" asc';
        $this->assertEquals($sql, $query->toSql());
    }

    public function test_build_entity_request_valid()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => 'and',
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'email',
                        'value' => 'john.doe@gmail.com',
                    ],
                    [
                        'type' => 'scope',
                        'name' => 'foo',
                        'parameters' => ['foo', 123.321, Fruit::Apple->value],
                    ],
                    [
                        'type' => 'group',
                        'operator' => 'or',
                        'filters' => [
                            [
                                'type' => 'entity_condition',
                                'operator' => 'Has',
                                'property' => 'posts',
                            ],
                            [
                                'type' => 'entity_condition',
                                'operator' => 'Has',
                                'property' => 'posts',
                                'count_operator' => '<',
                                'count' => 5,
                            ],
                            [
                                'type' => 'entity_condition',
                                'operator' => 'Has_Not',
                                'property' => 'friends',
                                'filter' => [
                                    'type' => 'condition',
                                    'operator' => '=',
                                    'property' => 'first_name',
                                    'value' => 'john',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'sort' => [
                [
                    'property' => 'posts.name',
                    'order' => 'desc',
                    'aggregation' => 'max',
                    'filter' => [
                        'type' => 'group',
                        'operator' => 'and',
                        'filters' => [
                            [
                                'type' => 'condition',
                                'operator' => '=',
                                'property' => 'name',
                                'value' => 'public',
                            ],
                        ],
                    ],
                ],
                [
                    'property' => 'birth_date',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_1"."owner_id" as "sort_key", max("alias_sub_posts_1"."name") as "sort_value" from (select "posts".* from "posts" '.
            'where ("posts"."name" = \'public\')) as "alias_sub_posts_1" '.
            'group by "alias_sub_posts_1"."owner_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'where ("users"."email" = \'john.doe@gmail.com\' and ("comment" = \'foo-123.321-apple\') and (exists (select * from "posts" '.
            'where "users"."id" = "posts"."owner_id") or (select count(*) from "posts" '.
            'where "users"."id" = "posts"."owner_id") < 5 or not exists (select * from "users" as "laravel_reserved_0" '.
            'inner join "friendships" '.
            'on "laravel_reserved_0"."id" = "friendships"."to_id" '.
            'where "users"."id" = "friendships"."from_id" and "laravel_reserved_0"."first_name" = \'john\'))) '.
            'order by "alias_sort_2"."sort_value" desc, "birth_date" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    #[DataProvider('providerBoolean')]
    public function test_build_entity_request_condition_operators(bool $and)
    {
        $operator = $and ? 'and' : 'or';
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => $operator,
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'email',
                        'value' => 'john.doe@gmail.com',
                    ],
                    [
                        'type' => 'condition',
                        'operator' => '<>',
                        'property' => 'email',
                        'value' => 'john.doe@gmail.com',
                    ],
                    [
                        'type' => 'condition',
                        'operator' => '>',
                        'property' => 'age',
                        'value' => 32,
                    ],
                    [
                        'type' => 'condition',
                        'operator' => '>=',
                        'property' => 'age',
                        'value' => 32,
                    ],
                    [
                        'type' => 'condition',
                        'operator' => '<',
                        'property' => 'age',
                        'value' => 32,
                    ],
                    [
                        'type' => 'condition',
                        'operator' => '<=',
                        'property' => 'age',
                        'value' => 32,
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'like',
                        'property' => 'email',
                        'value' => '%@gmail.com',
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'not_like',
                        'property' => 'email',
                        'value' => '%@gmail.com',
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'in',
                        'property' => 'age',
                        'value' => [10, 20],
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'not_in',
                        'property' => 'age',
                        'value' => [30, 40],
                    ],
                    [
                        'type' => 'group',
                        'operator' => 'and',
                        'filters' => [
                            [
                                'type' => 'condition',
                                'operator' => '=',
                                'property' => 'age',
                                'value' => 25,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "users" where ('.
            "\"users\".\"email\" = 'john.doe@gmail.com' $operator ".
            "\"users\".\"email\" <> 'john.doe@gmail.com' $operator ".
            "\"users\".\"age\" > 32 $operator ".
            "\"users\".\"age\" >= 32 $operator ".
            "\"users\".\"age\" < 32 $operator ".
            "\"users\".\"age\" <= 32 $operator ".
            "\"users\".\"email\" like '%@gmail.com' $operator ".
            "\"users\".\"email\" not like '%@gmail.com' $operator ".
            "\"users\".\"age\" in (10, 20) $operator ".
            "\"users\".\"age\" not in (30, 40) $operator ".
            '("users"."age" = 25)'.
            ') order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_scope_attribute()
    {
        if (! class_exists(EloquentScope::class)) {
            $this->assertTrue(true);

            return;
        }

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => 'and',
                'filters' => [
                    [
                        'type' => 'scope',
                        'name' => 'age',
                        'parameters' => [25],
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "users" '.
            'where (("age" = 25)) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_to_filter()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'Has',
                'property' => 'buyer',
                'filter' => [
                    'type' => 'condition',
                    'operator' => '=',
                    'property' => 'first_name',
                    'value' => 'john',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where (("purchases"."buyer_type" = \'user\' '.
            'and exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id" '.
            'and "users"."first_name" = \'john\'))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_condition()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'Has',
                'property' => 'buyer',
                'entities' => ['user'],
                'filter' => [
                    'type' => 'condition',
                    'operator' => '=',
                    'property' => 'first_name',
                    'value' => 'john',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where (("purchases"."buyer_type" = \'user\' '.
            'and exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id" '.
            'and "users"."first_name" = \'john\'))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_condition_without_filter()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'Has',
                'property' => 'buyer',
                'entities' => ['user'],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where (("purchases"."buyer_type" = \'user\' '.
            'and exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id"))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_condition_doesnt_have()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has_not',
                'property' => 'buyer',
                'entities' => ['user'],
                'filter' => [
                    'type' => 'condition',
                    'operator' => '=',
                    'property' => 'first_name',
                    'value' => 'john',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where (("purchases"."buyer_type" = \'user\' '.
            'and not exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id" '.
            'and "users"."first_name" = \'john\'))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_condition_or_has()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'group',
                'operator' => 'or',
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'amount',
                        'value' => 100,
                    ],
                    [
                        'type' => 'entity_condition',
                        'operator' => 'has',
                        'property' => 'buyer',
                        'entities' => ['user'],
                        'filter' => [
                            'type' => 'condition',
                            'operator' => '=',
                            'property' => 'first_name',
                            'value' => 'john',
                        ],
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where ("purchases"."amount" = 100 '.
            'or (("purchases"."buyer_type" = \'user\' '.
            'and exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id" '.
            'and "users"."first_name" = \'john\')))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_request_with_morph_condition_or_doesnt_have()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'filter' => [
                'type' => 'group',
                'operator' => 'or',
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'amount',
                        'value' => 100,
                    ],
                    [
                        'type' => 'entity_condition',
                        'operator' => 'has_not',
                        'property' => 'buyer',
                        'entities' => ['user'],
                        'filter' => [
                            'type' => 'condition',
                            'operator' => '=',
                            'property' => 'first_name',
                            'value' => 'john',
                        ],
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "purchases" '.
            'where ("purchases"."amount" = 100 '.
            'or (("purchases"."buyer_type" = \'user\' '.
            'and not exists (select * from "users" '.
            'where "purchases"."buyer_id" = "users"."id" '.
            'and "users"."first_name" = \'john\')))) '.
            'order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_one_or_many_sort_with_filter()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'purchases.amount',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'entity_condition',
                        'operator' => 'has',
                        'property' => 'tags',
                        'filter' => [
                            'type' => 'condition',
                            'operator' => '=',
                            'property' => 'name',
                            'value' => 'foo',
                        ],
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_purchases_1"."buyer_id" as "sort_key", count("alias_sub_purchases_1"."amount") as "sort_value" from (select "purchases".* from "purchases" '.
            'where "purchases"."buyer_type" = \'user\' and exists (select * from "tags" '.
            'inner join "taggables" '.
            'on "tags"."id" = "taggables"."tag_id" '.
            'where "purchases"."id" = "taggables"."taggable_id" and "taggables"."taggable_type" = \'purchase\' and "tags"."name" = \'foo\')) as "alias_sub_purchases_1" '.
            'group by "alias_sub_purchases_1"."buyer_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'order by coalesce("alias_sort_2"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_belongs_to_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [
                [
                    'property' => 'owner.email',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "posts".* from "posts" '.
            'left join (select "alias_sub_users_1"."id" as "sort_key", "alias_sub_users_1"."email" as "sort_value" from (select "users".* from "users") as "alias_sub_users_1") as "alias_sort_2" '.
            'on "posts"."owner_id" = "alias_sort_2"."sort_key" '.
            'order by "alias_sort_2"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_belongs_to_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [
                [
                    'property' => 'owner.email',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "posts".* from "posts" '.
            'left join (select "alias_sub_users_1"."id" as "sort_key", "alias_sub_users_1"."email" as "sort_value" from (select "users".* from "users" '.
            'where ("name" = \'validated\')) as "alias_sub_users_1") as "alias_sort_2" '.
            'on "posts"."owner_id" = "alias_sort_2"."sort_key" '.
            'order by "alias_sort_2"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_has_one_or_many_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'posts.name',
                    'aggregation' => 'count',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_1"."owner_id" as "sort_key", count("alias_sub_posts_1"."name") as "sort_value" from (select "posts".* from "posts") as "alias_sub_posts_1" '.
            'group by "alias_sub_posts_1"."owner_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'order by coalesce("alias_sort_2"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_has_one_or_many_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'publicPosts.name',
                    'aggregation' => 'count',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_1"."owner_id" as "sort_key", count("alias_sub_posts_1"."name") as "sort_value" from (select "posts".* from "posts" '.
            'where "posts"."name" = \'public\') as "alias_sub_posts_1" '.
            'group by "alias_sub_posts_1"."owner_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'order by coalesce("alias_sort_2"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_one_or_many_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'purchases.amount',
                    'aggregation' => 'sum',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_purchases_1"."buyer_id" as "sort_key", sum("alias_sub_purchases_1"."amount") as "sort_value" from (select "purchases".* from "purchases" '.
            'where "purchases"."buyer_type" = \'user\') as "alias_sub_purchases_1" '.
            'group by "alias_sub_purchases_1"."buyer_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'order by "alias_sort_2"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_one_or_many_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'purchases.amount',
                    'aggregation' => 'sum',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'expensive',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_purchases_1"."buyer_id" as "sort_key", sum("alias_sub_purchases_1"."amount") as "sort_value" from (select "purchases".* from "purchases" '.
            'where "purchases"."buyer_type" = \'user\' and ("purchases"."amount" >= 1000)) as "alias_sub_purchases_1" '.
            'group by "alias_sub_purchases_1"."buyer_id") as "alias_sort_2" '.
            'on "users"."id" = "alias_sort_2"."sort_key" '.
            'order by "alias_sort_2"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_belongs_to_many_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.id',
                    'aggregation' => 'count',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_users_2"."alias_from_id_1" as "sort_key", count("alias_sub_users_2"."id") as "sort_value" from (select "users".*, "friendships"."from_id" as "alias_from_id_1" from "users" '.
            'inner join "friendships" '.
            'on "users"."id" = "friendships"."to_id") as "alias_sub_users_2" '.
            'group by "alias_sub_users_2"."alias_from_id_1") as "alias_sort_3" '.
            'on "users"."id" = "alias_sort_3"."sort_key" '.
            'order by coalesce("alias_sort_3"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_belongs_to_many_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.id',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_users_2"."alias_from_id_1" as "sort_key", count("alias_sub_users_2"."id") as "sort_value" from (select "users".*, "friendships"."from_id" as "alias_from_id_1" from "users" '.
            'inner join "friendships" '.
            'on "users"."id" = "friendships"."to_id" '.
            'where ("name" = \'validated\')) as "alias_sub_users_2" '.
            'group by "alias_sub_users_2"."alias_from_id_1") as "alias_sort_3" '.
            'on "users"."id" = "alias_sort_3"."sort_key" '.
            'order by coalesce("alias_sort_3"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_to_many_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [
                [
                    'property' => 'tags.id',
                    'aggregation' => 'avg',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "posts".* from "posts" '.
            'left join (select "alias_sub_tags_2"."alias_taggable_id_1" as "sort_key", avg("alias_sub_tags_2"."id") as "sort_value" from (select "tags".*, "taggables"."taggable_id" as "alias_taggable_id_1" from "tags" '.
            'inner join "taggables" '.
            'on "tags"."id" = "taggables"."tag_id" and "taggables"."taggable_type" = \'post\') as "alias_sub_tags_2" '.
            'group by "alias_sub_tags_2"."alias_taggable_id_1") as "alias_sort_3" '.
            'on "posts"."id" = "alias_sort_3"."sort_key" '.
            'order by "alias_sort_3"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_to_many_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [
                [
                    'property' => 'publicTags.id',
                    'aggregation' => 'avg',
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "posts".* from "posts" '.
            'left join (select "alias_sub_tags_2"."alias_taggable_id_1" as "sort_key", avg("alias_sub_tags_2"."id") as "sort_value" from (select "tags".*, "taggables"."taggable_id" as "alias_taggable_id_1" from "tags" '.
            'inner join "taggables" '.
            'on "tags"."id" = "taggables"."tag_id" and "taggables"."taggable_type" = \'post\' '.
            'where "tags"."name" = \'public\') as "alias_sub_tags_2" '.
            'group by "alias_sub_tags_2"."alias_taggable_id_1") as "alias_sort_3" '.
            'on "posts"."id" = "alias_sort_3"."sort_key" '.
            'order by "alias_sort_3"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morphed_by_many_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'tag',
            'sort' => [
                [
                    'property' => 'posts.name',
                    'aggregation' => 'min',
                    'filter' => [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'name',
                        'value' => 'public',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "tags".* from "tags" '.
            'left join (select "alias_sub_posts_2"."alias_tag_id_1" as "sort_key", min("alias_sub_posts_2"."name") as "sort_value" from (select "posts".*, "taggables"."tag_id" as "alias_tag_id_1" from "posts" '.
            'inner join "taggables" '.
            'on "posts"."id" = "taggables"."taggable_id" and "taggables"."taggable_type" = \'post\' '.
            'where "posts"."name" = \'public\') as "alias_sub_posts_2" '.
            'group by "alias_sub_posts_2"."alias_tag_id_1") as "alias_sort_3" '.
            'on "tags"."id" = "alias_sort_3"."sort_key" '.
            'order by "alias_sort_3"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morphed_by_many_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'tag',
            'sort' => [
                [
                    'property' => 'posts.name',
                    'aggregation' => 'min',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "tags".* from "tags" '.
            'left join (select "alias_sub_posts_2"."alias_tag_id_1" as "sort_key", min("alias_sub_posts_2"."name") as "sort_value" from (select "posts".*, "taggables"."tag_id" as "alias_tag_id_1" from "posts" '.
            'inner join "taggables" '.
            'on "posts"."id" = "taggables"."taggable_id" and "taggables"."taggable_type" = \'post\' '.
            'where ("posts"."name" = \'validated\')) as "alias_sub_posts_2" '.
            'group by "alias_sub_posts_2"."alias_tag_id_1") as "alias_sort_3" '.
            'on "tags"."id" = "alias_sort_3"."sort_key" '.
            'order by "alias_sort_3"."sort_value" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_has_many_through_sort_simple()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'childrenPosts.name',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'name',
                        'value' => 'foo',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_2"."alias_parent_id_1" as "sort_key", count("alias_sub_posts_2"."name") as "sort_value" from (select "posts".*, "users"."parent_id" as "alias_parent_id_1" from "posts" '.
            'inner join "users" '.
            'on "users"."id" = "posts"."owner_id" '.
            'where "posts"."name" = \'foo\') as "alias_sub_posts_2" '.
            'group by "alias_sub_posts_2"."alias_parent_id_1") as "alias_sort_3" '.
            'on "users"."id" = "alias_sort_3"."sort_key" '.
            'order by coalesce("alias_sort_3"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_has_many_through_sort_complex()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'childrenPosts.name',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_2"."alias_parent_id_1" as "sort_key", count("alias_sub_posts_2"."name") as "sort_value" from (select "posts".*, "users"."parent_id" as "alias_parent_id_1" from "posts" '.
            'inner join "users" '.
            'on "users"."id" = "posts"."owner_id" '.
            'where ("posts"."name" = \'validated\')) as "alias_sub_posts_2" '.
            'group by "alias_sub_posts_2"."alias_parent_id_1") as "alias_sort_3" '.
            'on "users"."id" = "alias_sort_3"."sort_key" '.
            'order by coalesce("alias_sort_3"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_relationship_morph_to_sort()
    {
        $this->expectExceptionMessage('MorphTo relations not managed for sorting');
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'purchase',
            'sort' => [
                [
                    'property' => 'buyer.email',
                ],
            ],
        ]);
    }

    public function test_build_entity_relationship_missing_arragration()
    {
        $this->expectExceptionMessage('Invalid "to many" sort on property \'friends.id\', it must have an aggregation function');
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.id',
                ],
            ],
        ]);
    }

    public function test_build_entity_sort_nested_relations_without_subquery()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.posts.tags.id',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'name',
                        'value' => 'foo',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_users_2"."alias_from_id_1" as "sort_key", count("alias_sub_tags_5"."id") as "sort_value" '.
            'from (select "users".*, "friendships"."from_id" as "alias_from_id_1" from "users" '.
            'inner join "friendships" '.
            'on "users"."id" = "friendships"."to_id") as "alias_sub_users_2" '.
            'inner join (select "posts".* from "posts") as "alias_sub_posts_3" '.
            'on "alias_sub_users_2"."id" = "alias_sub_posts_3"."owner_id" '.
            'inner join (select "tags".*, "taggables"."taggable_id" as "alias_taggable_id_4" from "tags" '.
            'inner join "taggables" '.
            'on "tags"."id" = "taggables"."tag_id" and "taggables"."taggable_type" = \'post\' '.
            'where "tags"."name" = \'foo\') as "alias_sub_tags_5" '.
            'on "alias_sub_posts_3"."id" = "alias_sub_tags_5"."alias_taggable_id_4" '.
            'group by "alias_sub_users_2"."alias_from_id_1") as "alias_sort_6" '.
            'on "users"."id" = "alias_sort_6"."sort_key" '.
            'order by coalesce("alias_sort_6"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    #[DataProvider('providerBoolean')]
    public function test_build_entity_request_contains_operators(bool $and)
    {
        $operator = $and ? 'and' : 'or';
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => $operator,
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => 'contains',
                        'property' => 'favorite_fruits',
                        'value' => Fruit::Apple->value,
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'not_contains',
                        'property' => 'favorite_fruits',
                        'value' => Fruit::Orange->value,
                    ],
                ],
            ],
        ]);

        $connectionName = config('database.default');
        $driver = config("database.connections.{$connectionName}.driver");

        if ($driver === 'sqlite') {
            $missingSql = fn (string $value, string $alias) => 'exists (select * from json_each(\'["'.$value.'"]\') as '.$alias.' where not exists '
                .'(select 1 from json_each("users"."favorite_fruits") where "json_each"."value" is '.$alias.'.value))';
            $containsSql = 'not '.$missingSql(Fruit::Apple->value, 'alias_needle_1');
            $notContainsSql = $missingSql(Fruit::Orange->value, 'alias_needle_2');
        } elseif ($driver === 'pgsql') {
            $containsSql = '("users"."favorite_fruits")::jsonb @> \'"'.Fruit::Apple->value.'"\'';
            $notContainsSql = 'not ("users"."favorite_fruits")::jsonb @> \'"'.Fruit::Orange->value.'"\'';
        } elseif ($driver === 'sqlsrv') {
            $missingSql = function (string $value, string $needle, string $item) {
                $sameValue = $this->getSqlServerSameJsonValue($item, $needle);

                return 'exists (select * from openjson(\'["'.$value.'"]\') as '.$needle.' where not exists '
                    .'(select * from openjson([users].[favorite_fruits]) as '.$item.' where '.$sameValue.'))';
            };
            $containsSql = 'not '.$missingSql(Fruit::Apple->value, 'alias_needle_1', 'alias_item_2');
            $notContainsSql = $missingSql(Fruit::Orange->value, 'alias_needle_3', 'alias_item_4');
        } else {
            $containsSql = 'json_contains(`users`.`favorite_fruits`, \'\"'.Fruit::Apple->value.'\"\')';
            $notContainsSql = 'not json_contains(`users`.`favorite_fruits`, \'\"'.Fruit::Orange->value.'\"\')';
        }

        if ($driver === 'sqlsrv') {
            $rawSql = 'select * from [users] where ('.$containsSql.' '.$operator.' '.$notContainsSql.') order by [id] asc';
        } elseif ($driver !== 'sqlite' && $driver !== 'pgsql') {
            $rawSql = 'select * from `users` where ('.$containsSql.' '.$operator.' '.$notContainsSql.') order by `id` asc';
        } else {
            $rawSql = 'select * from "users" where ('.$containsSql.' '.$operator.' '.$notContainsSql.') order by "id" asc';
        }

        $this->assertEquals($rawSql, $query->toRawSql());
        $query->get();
    }

    public function test_build_entity_request_entity_condition_object_nested()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'metadata',
                'filter' => [
                    'type' => 'entity_condition',
                    'operator' => 'has',
                    'property' => 'address',
                    'filter' => [
                        'type' => 'condition',
                        'operator' => '=',
                        'property' => 'city',
                        'value' => 'Paris',
                    ],
                ],
            ],
        ]);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('metadata', $rawSql);
        $this->assertStringContainsString('address', $rawSql);
        $this->assertStringContainsString('city', $rawSql);
        $this->assertStringContainsString('Paris', $rawSql);
        $query->get();
    }

    #[DataProvider('providerBoolean')]
    public function test_build_entity_request_entity_condition_object_group(bool $and)
    {
        $operator = $and ? 'and' : 'or';
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'metadata',
                'filter' => [
                    'type' => 'entity_condition',
                    'operator' => 'has',
                    'property' => 'address',
                    'filter' => [
                        'type' => 'group',
                        'operator' => $operator,
                        'filters' => [
                            [
                                'type' => 'condition',
                                'operator' => '=',
                                'property' => 'city',
                                'value' => 'Paris',
                            ],
                            [
                                'type' => 'condition',
                                'operator' => '<>',
                                'property' => 'zip',
                                'value' => '75000',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('metadata', $rawSql);
        $this->assertStringContainsString('city', $rawSql);
        $this->assertStringContainsString('Paris', $rawSql);
        $this->assertStringContainsString('zip', $rawSql);
        $this->assertStringContainsString('75000', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_entity_condition_object_one_level()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'metadata',
                'filter' => [
                    'type' => 'condition',
                    'operator' => 'like',
                    'property' => 'label',
                    'value' => '%test%',
                ],
            ],
        ]);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('metadata', $rawSql);
        $this->assertStringContainsString('label', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_entity_condition_object_has_without_filter()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'metadata',
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "users" where "users"."metadata" is not null order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());
        $query->get();
    }

    public function test_build_entity_request_entity_condition_object_has_not_without_filter()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has_not',
                'property' => 'metadata',
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select * from "users" where "users"."metadata" is null order by "id" asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());
        $query->get();
    }

    public function test_build_entity_request_entity_condition_object_has_not_with_filter()
    {
        $this->expectExceptionMessage("Operator 'has_not' with filter is not supported on non-relationship property 'metadata'");
        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has_not',
                'property' => 'metadata',
                'filter' => [
                    'type' => 'condition',
                    'operator' => '=',
                    'property' => 'label',
                    'value' => 'foo',
                ],
            ],
        ]);
    }

    public function test_build_entity_request_entity_condition_object_with_count()
    {
        $this->expectExceptionMessage("Options 'count_operator' and 'count' are not supported on non-relationship property 'metadata'");
        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'entity_condition',
                'operator' => 'has',
                'property' => 'metadata',
                'count' => 2,
                'count_operator' => '>=',
            ],
        ]);
    }

    public function test_build_entity_request_entity_condition_object_with_scope()
    {
        $this->expectExceptionMessage('Scopes are not supported inside non-relationship entity conditions');
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(
            new EntityCondition(
                'metadata',
                EntityConditionOperator::Has,
                new Scope('foo'),
            )
        );
        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }

    #[DataProvider('providerBoolean')]
    public function test_build_entity_request_has_key(bool $and)
    {
        $operator = $and ? 'and' : 'or';
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => [
                'type' => 'group',
                'operator' => $operator,
                'filters' => [
                    [
                        'type' => 'condition',
                        'operator' => 'has_key',
                        'property' => 'metadata',
                        'value' => 'address',
                    ],
                    [
                        'type' => 'condition',
                        'operator' => 'has_not_key',
                        'property' => 'metadata',
                        'value' => 'label',
                    ],
                ],
            ],
        ]);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('metadata', $rawSql);
        $this->assertStringContainsString('address', $rawSql);
        $this->assertStringContainsString('label', $rawSql);
        $query->get();
    }

    public function test_build_entity_sort_object_json_column()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                ['property' => 'metadata.address.city'],
            ],
        ]);

        // the JSON selector depends on the driver and on the Laravel version (e.g. json_value() on MariaDB since Laravel 12)
        $value = DB::connection()->getQueryGrammar()->wrap('metadata->address->city');
        $rawSql = str_replace('VALUE', $value, $this->getRawSqlAccordingDriver('select * from "users" order by VALUE asc'));
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_sort_mixed_relation_and_object()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'posts.owner.metadata.address.city',
                    'aggregation' => 'min',
                ],
            ],
        ]);

        // the JSON selector depends on the driver and on the Laravel version (e.g. json_value() on MariaDB since Laravel 12)
        $value = DB::connection()->getQueryGrammar()->wrap('alias_sub_users_2.metadata->address->city');
        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_posts_1"."owner_id" as "sort_key", min(VALUE) as "sort_value" '.
            'from (select "posts".* from "posts") as "alias_sub_posts_1" '.
            'inner join (select "users".* from "users") as "alias_sub_users_2" '.
            'on "alias_sub_posts_1"."owner_id" = "alias_sub_users_2"."id" '.
            'group by "alias_sub_posts_1"."owner_id") as "alias_sort_3" '.
            'on "users"."id" = "alias_sort_3"."sort_key" '.
            'order by "alias_sort_3"."sort_value" asc'
        );
        $rawSql = str_replace('VALUE', $value, $rawSql);
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_sort_mixed_relation_and_object_missing_aggregation()
    {
        $this->expectExceptionMessage("Invalid \"to many\" sort on property 'posts.owner.metadata.address.city', it must have an aggregation function");
        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'posts.owner.metadata.address.city',
                ],
            ],
        ]);
    }

    public function test_build_entity_sort_nested_relations_with_subquery()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.publicPosts.tags.id',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'scope',
                        'name' => 'validated',
                    ],
                ],
            ],
        ]);

        $rawSql = $this->getRawSqlAccordingDriver(
            'select "users".* from "users" '.
            'left join (select "alias_sub_users_2"."alias_from_id_1" as "sort_key", count("alias_sub_tags_5"."id") as "sort_value" '.
            'from (select "users".*, "friendships"."from_id" as "alias_from_id_1" from "users" '.
            'inner join "friendships" '.
            'on "users"."id" = "friendships"."to_id") as "alias_sub_users_2" '.
            'inner join (select "posts".* from "posts" '.
            'where "posts"."name" = \'public\') as "alias_sub_posts_3" '.
            'on "alias_sub_users_2"."id" = "alias_sub_posts_3"."owner_id" '.
            'inner join (select "tags".*, "taggables"."taggable_id" as "alias_taggable_id_4" from "tags" '.
            'inner join "taggables" '.
            'on "tags"."id" = "taggables"."tag_id" and "taggables"."taggable_type" = \'post\' '.
            'where ("name" = \'validated\')) as "alias_sub_tags_5" '.
            'on "alias_sub_posts_3"."id" = "alias_sub_tags_5"."alias_taggable_id_4" '.
            'group by "alias_sub_users_2"."alias_from_id_1") as "alias_sort_6" '.
            'on "users"."id" = "alias_sort_6"."sort_key" '.
            'order by coalesce("alias_sort_6"."sort_value", 0) asc'
        );
        $this->assertEquals($rawSql, $query->toRawSql());

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_sort_with_scope_nested_in_group()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'friends.publicPosts.tags.id',
                    'aggregation' => 'count',
                    'filter' => [
                        'type' => 'group',
                        'operator' => 'and',
                        'filters' => [
                            [
                                'type' => 'scope',
                                'name' => 'validated',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        // The scope inside the group must trigger a subquery join (joinSub),
        // so the SQL should contain a subquery alias like "alias_sub_tags_"
        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('alias_sub_tags_', $rawSql);

        // just verify that query works and doesn't throw exception
        $query->get();
    }

    public function test_build_entity_sort_multiple_to_many_with_unsafe_aggregation_works()
    {
        // each to-many sort is aggregated in its own subquery, so there is no cartesian product
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'posts.name',
                    'aggregation' => 'count',
                ],
                [
                    'property' => 'friends.id',
                    'aggregation' => 'sum',
                ],
            ],
        ]);

        $query->get();
        $this->assertTrue(true);
    }

    public function test_build_entity_sort_multiple_to_many_with_safe_aggregation_works()
    {
        $query = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [
                [
                    'property' => 'posts.name',
                    'aggregation' => 'min',
                ],
                [
                    'property' => 'friends.email',
                    'aggregation' => 'max',
                ],
            ],
        ]);

        $query->get();
        $this->assertTrue(true);
    }

    public function test_build_entity_request_scope_cast_carbon()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('carbon', ['2026-03-26']));
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('2026-03-26', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_scope_null_carbon_is_not_cast()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('carbon', [null]));
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $this->assertStringContainsString('is null', $query->toSql());
        $query->get();
    }

    public function test_build_entity_request_scope_cast_datetime()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('dateTime', ['2026-03-26 10:00:00']));
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('2026-03-26', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_morph_condition_or_has_with_filter()
    {
        Purchase::factory()->for(User::factory(), 'buyer')->create();

        $entityRequest = new EntityRequest(Purchase::class);
        $group = new Group(GroupOperator::Or);
        $group->add(new Condition('amount', ConditionOperator::Equal, 100));
        $group->add(new MorphCondition(
            'buyer',
            EntityConditionOperator::Has,
            ['user'],
            new Condition('first_name', ConditionOperator::Equal, 'john'),
        ));
        $entityRequest->setFilter($group);
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('or ((', $rawSql);
        $this->assertStringContainsString('buyer_type', $rawSql);
        $this->assertStringContainsString('first_name', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_object_entity_condition_or_has()
    {
        $entityRequest = new EntityRequest(User::class);
        $group = new Group(GroupOperator::Or);
        $group->add(new Condition('email', ConditionOperator::Equal, 'john@example.com'));
        $group->add(new EntityCondition('metadata', EntityConditionOperator::Has));
        $entityRequest->setFilter($group);
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $expected = $this->getRawSqlAccordingDriver('or "users"."metadata" is not null');
        $this->assertStringContainsString($expected, $rawSql);
        $query->get();
    }

    public function test_build_entity_request_scope_cast_untyped_parameter()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new Scope('notUsable', ['test_value']));
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $this->assertStringContainsString('test_value', $rawSql);
        $query->get();
    }

    public function test_build_entity_request_object_entity_condition_or_has_not()
    {
        $entityRequest = new EntityRequest(User::class);
        $group = new Group(GroupOperator::Or);
        $group->add(new Condition('email', ConditionOperator::Equal, 'john@example.com'));
        $group->add(new EntityCondition('metadata', EntityConditionOperator::HasNot));
        $entityRequest->setFilter($group);
        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $rawSql = $query->toRawSql();
        $expected = $this->getRawSqlAccordingDriver('or "users"."metadata" is null');
        $this->assertStringContainsString($expected, $rawSql);
        $query->get();
    }

    public function test_build_entity_request_unsupported_condition_class()
    {
        $entityRequest = new EntityRequest(User::class);
        $entityRequest->setFilter(new class extends AbstractCondition {});

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported condition class');
        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }

    public function test_build_entity_request_scope_not_backed_enum_parameter()
    {
        $model = new class extends User
        {
            public function scopeNotBacked($query, ?NotBacked $value = null) {}
        };
        $entityRequest = new EntityRequest(get_class($model));
        $entityRequest->setFilter(new Scope('notBacked', ['foo']));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("enum 'App\\Enums\\NotBacked' must be backed");
        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }
}
