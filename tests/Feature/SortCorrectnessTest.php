<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\User;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Models\CrossDatabasePost;
use Tests\Models\QualifiedTablePost;
use Tests\Models\SortTestUser;
use Tests\TestCase;

class SortCorrectnessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // tables are not refreshed between tests, start from empty tables (rolled back after each test)
        foreach (['taggables', 'friendships', 'posts', 'purchases', 'tags'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('users')->update(['parent_id' => null]);
        DB::table('users')->delete();
    }

    private function createPost(User $owner, string $name = 'foo'): int
    {
        return DB::table('posts')->insertGetId(['owner_id' => $owner->id, 'name' => $name]);
    }

    public function test_belongs_to_many_sort_keeps_parents_without_related()
    {
        $withFriend = User::factory()->create();
        $alone = User::factory()->create();
        $withFriend->friends()->attach(User::factory()->create());

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'friends.id', 'aggregation' => 'count']],
        ])->pluck('id')->all();

        $this->assertCount(3, $ids);
        $this->assertContains($alone->id, $ids);
    }

    public function test_has_many_through_sort_keeps_parents_without_related()
    {
        $parent = User::factory()->create();
        User::factory()->create(['parent_id' => $parent->id]);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'childrenPosts.name', 'aggregation' => 'count']],
        ])->pluck('id')->all();

        $this->assertCount(2, $ids);
    }

    public function test_nested_sort_keeps_parents_without_related()
    {
        $a = User::factory()->create();
        User::factory()->create();
        $this->createPost($a);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'posts.owner.id', 'aggregation' => 'max']],
        ])->pluck('id')->all();

        $this->assertCount(2, $ids);
    }

    public function test_entity_condition_in_sort_filter_does_not_filter_rows()
    {
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();
        Purchase::factory()->for($u1, 'buyer')->create(['amount' => 10]);
        Purchase::factory()->for($u2, 'buyer')->create(['amount' => 20]);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [[
                'property' => 'purchases.amount',
                'aggregation' => 'sum',
                'filter' => [
                    'type' => 'entity_condition',
                    'operator' => 'has',
                    'property' => 'tags',
                ],
            ]],
        ])->pluck('id')->all();

        $this->assertCount(2, $ids);
    }

    public function test_entity_condition_in_sort_filter_does_not_bypass_main_filter()
    {
        $u1 = User::factory()->create(['name' => 'keep']);
        User::factory()->create(['name' => 'drop']);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => '=', 'property' => 'name', 'value' => 'keep'],
            'sort' => [[
                'property' => 'purchases.amount',
                'aggregation' => 'sum',
                'filter' => [
                    'type' => 'entity_condition',
                    'operator' => 'has',
                    'property' => 'tags',
                ],
            ]],
        ])->pluck('id')->all();

        $this->assertEquals([$u1->id], $ids);
    }

    public function test_count_sort_is_correct_with_two_to_many_sorts()
    {
        // a: 2 posts, 1 friend ; b: 1 post, 3 friends
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a);
        $this->createPost($a);
        $this->createPost($b);
        $a->friends()->attach(User::factory()->create());
        $b->friends()->attach(User::factory()->count(3)->create());

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => 'in', 'property' => 'id', 'value' => [$a->id, $b->id]],
            'sort' => [
                ['property' => 'posts.id', 'aggregation' => 'count', 'order' => 'desc'],
                ['property' => 'friends.id', 'aggregation' => 'count'],
            ],
        ])->pluck('id')->all();

        $this->assertEquals([$a->id, $b->id], $ids);
    }

    public function test_mixed_to_one_and_to_many_sort()
    {
        $owner = User::factory()->create();
        $this->createPost($owner);
        $this->createPost($owner);

        $q = EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [
                ['property' => 'owner.email'],
                ['property' => 'tags.id', 'aggregation' => 'count'],
            ],
        ]);
        $this->assertCount(2, $q->get());
    }

    public function test_count_sort_without_property()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $c = User::factory()->create();
        $this->createPost($a);
        $this->createPost($a);
        $this->createPost($c);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'posts', 'aggregation' => 'count', 'order' => 'desc']],
        ])->pluck('id')->all();

        $this->assertEquals([$a->id, $c->id, $b->id], $ids);
    }

    public function test_count_sort_without_property_with_filter()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'foo');
        $this->createPost($b, 'foo');
        $this->createPost($b, 'foo');
        $this->createPost($a, 'bar');
        $this->createPost($a, 'bar');

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [[
                'property' => 'posts',
                'aggregation' => 'count',
                'order' => 'desc',
                'filter' => ['type' => 'condition', 'property' => 'name', 'value' => 'foo'],
            ]],
        ])->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_nested_count_sort_without_property()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $friendWithPosts = User::factory()->create();
        $friendWithoutPost = User::factory()->create();
        $this->createPost($friendWithPosts);
        $this->createPost($friendWithPosts);
        $a->friends()->attach($friendWithoutPost);
        $b->friends()->attach($friendWithPosts);

        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => 'in', 'property' => 'id', 'value' => [$a->id, $b->id]],
            'sort' => [['property' => 'friends.posts', 'aggregation' => 'count', 'order' => 'desc']],
        ])->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_sort_without_property_requires_count()
    {
        $this->expectExceptionMessage("Invalid sort on relationship 'posts', only count aggregation is allowed without property");

        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'posts', 'aggregation' => 'max']],
        ]);
    }

    public function test_sort_through_relation_with_order_and_limit()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $c = User::factory()->create();
        $this->createPost($a, 'z');
        $this->createPost($a, 'b');
        $this->createPost($a, 'c');
        $this->createPost($b, 'y');
        $this->createPost($c, 'a');
        $this->createPost($c, 'a');

        // limit is per user: "z" is not one of the 2 last posts of "a"
        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'lastPosts.name', 'aggregation' => 'max']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$c->id, $a->id, $b->id], $ids);
    }

    public function test_sort_through_ordered_relation_without_limit()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'z');
        $this->createPost($b, 'a');
        $this->createPost($b, 'y');

        // the relation order has no effect without limit (dropped with its bindings on sql server only)
        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'orderedPosts.name', 'aggregation' => 'max']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_sort_through_relation_with_restricted_select()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'b');
        $this->createPost($b, 'a');

        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'slimPosts.name', 'aggregation' => 'max']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_sort_through_relation_with_qualified_table()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'b');
        $this->createPost($b, 'a');

        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'qualifiedPosts.name', 'aggregation' => 'max']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_morph_condition_in_sort_filter_inside_object_throws()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MorphCondition is not supported inside non-relationship entity conditions');

        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [[
                'property' => 'friends.metadata.label',
                'aggregation' => 'max',
                'filter' => ['type' => 'entity_condition', 'operator' => 'has', 'property' => 'buyer', 'entities' => ['user']],
            ]],
        ]);
    }

    public function test_sort_through_relation_and_object_with_filter()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $a->friends()->attach([
            User::factory()->create(['metadata' => ['label' => 'b']])->id,
            User::factory()->create(['metadata' => ['label' => 'z']])->id,
        ]);
        $b->friends()->attach(User::factory()->create(['metadata' => ['label' => 'c']]));

        // without the filter, max label of "a" would be "z"
        $ids = EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'filter' => ['type' => 'condition', 'operator' => 'in', 'property' => 'id', 'value' => [$a->id, $b->id]],
            'sort' => [[
                'property' => 'friends.metadata.label',
                'aggregation' => 'max',
                'filter' => ['type' => 'condition', 'operator' => '<>', 'property' => 'label', 'value' => 'z'],
            ]],
        ])->pluck('id')->all();

        $this->assertEquals([$a->id, $b->id], $ids);
    }

    public function test_filter_on_sort_without_relationship_throws()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Options 'filter' and 'aggregation' are only supported on sorts through a relationship");

        EloquentBuilderFactory::fromInputs([
            'entity' => 'user',
            'sort' => [['property' => 'email', 'filter' => ['type' => 'condition', 'property' => 'email', 'value' => 'x']]],
        ]);
    }

    public function test_sort_through_has_one_matching_several_rows()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'a');
        $this->createPost($a, 'z');
        $this->createPost($b, 'm');

        // the newest post of "a" is "z", each user is returned once
        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'newestPost.name']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$b->id, $a->id], $ids);
    }

    public function test_sort_through_ordered_relation_with_global_scope()
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->createPost($a, 'a');
        $this->createPost($a, 'z');
        $this->createPost($a, 'hidden');
        $this->createPost($b, 'c');

        // the preferred post of "a" is "a" (bindings of the relation order and of the global scope must not be swapped)
        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'preferredPost.name']],
        ], SortTestUser::class)->pluck('id')->all();

        $this->assertEquals([$a->id, $b->id], $ids);
    }

    public function test_sort_from_model_with_qualified_table()
    {
        $a = User::factory()->create(['email' => 'b@test.com']);
        $b = User::factory()->create(['email' => 'a@test.com']);
        $postA = $this->createPost($a);
        $postB = $this->createPost($b);

        $ids = EloquentBuilderFactory::fromInputs([
            'sort' => [['property' => 'owner.email']],
        ], QualifiedTablePost::class)->pluck('id')->all();

        $this->assertEquals([$postB, $postA], $ids);
    }

    public function test_sort_through_relation_in_another_database_qualifies_the_table()
    {
        config(['database.connections.secondary' => ['driver' => 'sqlite', 'database' => 'secondary_db', 'prefix' => '']]);

        $entityRequest = new EntityRequest(CrossDatabasePost::class);
        $entityRequest->addSort('owner.email');

        $sql = EloquentBuilderFactory::fromEntityRequest($entityRequest)->toSql();

        $this->assertStringContainsString('from "secondary_db"."users"', $sql);
    }

    public function test_sort_through_relation_in_database_without_name_keeps_the_table()
    {
        config(['database.connections.secondary' => ['driver' => 'sqlite', 'database' => '', 'prefix' => '']]);

        $entityRequest = new EntityRequest(CrossDatabasePost::class);
        $entityRequest->addSort('owner.email');

        $sql = EloquentBuilderFactory::fromEntityRequest($entityRequest)->toSql();

        $this->assertStringContainsString('from "users")', $sql);
    }

    /**
     * sql server rejects an order by in a subquery without limit, other drivers keep it
     */
    public function test_sort_through_ordered_relation_drops_its_order_on_sqlsrv()
    {
        $defaultConnection = config('database.default');
        config(['database.default' => 'sqlsrv']);

        try {
            $sql = EloquentBuilderFactory::fromInputs([
                'sort' => [['property' => 'orderedPosts.name', 'aggregation' => 'max']],
            ], SortTestUser::class)->toSql();
        } finally {
            // the test transaction is rolled back on the default connection
            config(['database.default' => $defaultConnection]);
        }

        $this->assertStringNotContainsString('order by case when', $sql);
    }

    public function test_aggregation_on_to_one_sort_throws()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('aggregation is not supported');

        EloquentBuilderFactory::fromInputs([
            'entity' => 'post',
            'sort' => [['property' => 'owner.email', 'aggregation' => 'max']],
        ]);
    }
}
