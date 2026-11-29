<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\User;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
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
}
