<?php

namespace Tests\Feature;

use App\Enums\Fruit;
use Comhon\EntityRequester\Database\AliasCounter;
use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityCondition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Enums\EntityConditionOperator;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use JsonException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Models\JsonArrayItem;
use Tests\Models\MysqlJsonArrayItem;
use Tests\Models\Needle;
use Tests\Models\PgsqlJsonArrayItem;
use Tests\Models\SqlsrvJsonArrayItem;
use Tests\TestCase;

class JsonContainsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('json_array_items');
        Schema::create('json_array_items', function (Blueprint $table) {
            $table->id();
            $table->json('tags');
            $table->json('data');
        });

        foreach ([['apple', 'orange', 'kiwi'], ['apple'], ['orange'], []] as $tags) {
            JsonArrayItem::create(['tags' => $tags, 'data' => ['tags' => $tags]]);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('json_array_items');
        Schema::dropIfExists('needle');

        parent::tearDown();
    }

    /**
     * @return list<int>
     */
    private function getIds(array $filter): array
    {
        return EloquentBuilderFactory::fromInputs(['filter' => $filter], JsonArrayItem::class)
            ->pluck('id')
            ->all();
    }

    public static function providerContains(): array
    {
        return [
            ['contains', 'apple', [1, 2]],
            ['contains', ['apple'], [1, 2]],
            ['contains', ['apple', 'orange'], [1]],
            ['contains', ['apple', 'banana'], []],
            ['contains', [], [1, 2, 3, 4]],
            ['not_contains', 'apple', [3, 4]],
            ['not_contains', ['apple'], [3, 4]],
            ['not_contains', ['apple', 'orange'], [2, 3, 4]],
            ['not_contains', ['apple', 'banana'], [1, 2, 3, 4]],
            ['not_contains', [], []],
        ];
    }

    #[DataProvider('providerContains')]
    public function test_contains_on_json_column(string $operator, string|array $value, array $expectedIds)
    {
        $ids = $this->getIds(['type' => 'condition', 'property' => 'tags', 'operator' => $operator, 'value' => $value]);

        $this->assertEquals($expectedIds, $ids);
    }

    #[DataProvider('providerContains')]
    public function test_contains_on_json_path(string $operator, string|array $value, array $expectedIds)
    {
        $ids = $this->getIds([
            'type' => 'entity_condition',
            'operator' => 'has',
            'property' => 'data',
            'filter' => ['type' => 'condition', 'property' => 'tags', 'operator' => $operator, 'value' => $value],
        ]);

        $this->assertEquals($expectedIds, $ids);
    }

    /**
     * an empty "in" list matches nothing, like an empty "contains" list matches everything
     */
    public function test_empty_in_lists()
    {
        $this->assertEquals([], $this->getIds(['type' => 'condition', 'property' => 'id', 'operator' => 'in', 'value' => []]));
        $this->assertEquals([1, 2, 3, 4], $this->getIds(['type' => 'condition', 'property' => 'id', 'operator' => 'not_in', 'value' => []]));
    }

    public function test_contains_with_null_values()
    {
        JsonArrayItem::create(['tags' => ['apple', null], 'data' => []]);

        $condition = ['type' => 'condition', 'property' => 'tags'];
        $this->assertEquals([], $this->getIds([...$condition, 'operator' => 'contains', 'value' => ['banana']]));
        $this->assertEquals([1, 2, 3, 4, 5], $this->getIds([...$condition, 'operator' => 'not_contains', 'value' => ['banana']]));
        $this->assertEquals([5], $this->getIds([...$condition, 'operator' => 'contains', 'value' => [null]]));
    }

    public function test_contains_on_json_path_holding_a_string()
    {
        JsonArrayItem::create(['tags' => [], 'data' => ['tags' => '["apple"]']]);

        $ids = $this->getIds([
            'type' => 'entity_condition',
            'operator' => 'has',
            'property' => 'data',
            'filter' => ['type' => 'condition', 'property' => 'tags', 'operator' => 'contains', 'value' => ['apple']],
        ]);

        $this->assertEquals([1, 2], $ids);
    }

    public function test_contains_float_value()
    {
        JsonArrayItem::create(['tags' => [1.5], 'data' => []]);

        $condition = ['type' => 'condition', 'property' => 'tags', 'operator' => 'contains'];
        $this->assertEquals([5], $this->getIds([...$condition, 'value' => 1.5]));
        $this->assertEquals([5], $this->getIds([...$condition, 'value' => [1.5]]));
    }

    public static function providerInvalidContainsValues(): array
    {
        return [
            [[1 => 'apple']],
            [[['apple']]],
            [[Carbon::parse('2024-01-01')]],
        ];
    }

    #[DataProvider('providerInvalidContainsValues')]
    public function test_contains_with_invalid_value_throws(mixed $value)
    {
        $entityRequest = new EntityRequest(JsonArrayItem::class);
        $entityRequest->setFilter(new Condition('tags', ConditionOperator::NotContains, $value));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("value of 'not_contains' condition must be a scalar or a list of scalars");

        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }

    public static function providerUnencodableContainsValues(): array
    {
        return [
            [JsonArrayItem::class, INF],
            [JsonArrayItem::class, ['apple', "\xff"]],
            [PgsqlJsonArrayItem::class, INF],
            [PgsqlJsonArrayItem::class, ['apple', "\xff"]],
        ];
    }

    /**
     * values built in code skip the importer checks
     */
    #[DataProvider('providerUnencodableContainsValues')]
    public function test_contains_with_unencodable_value_throws(string $modelClass, mixed $value)
    {
        $entityRequest = new EntityRequest($modelClass);
        $entityRequest->setFilter(new Condition('tags', ConditionOperator::Contains, $value));

        $this->expectException(JsonException::class);

        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }

    public function test_contains_enum_value()
    {
        JsonArrayItem::create(['tags' => [Fruit::Apple->value], 'data' => []]);

        $entityRequest = new EntityRequest(JsonArrayItem::class);
        $entityRequest->setFilter(new Condition('tags', ConditionOperator::Contains, [Fruit::Apple]));

        $this->assertEquals([1, 2, 5], EloquentBuilderFactory::fromEntityRequest($entityRequest)->pluck('id')->all());
    }

    public static function providerExactContainsValues(): array
    {
        return [
            ['mango', []],
            ['lime', []],
            ['7', []],
            [7.0, [5]],
            ['Mango', [5]],
            [9007199254740992, []],
            [9007199254740993, [5]],
        ];
    }

    /**
     * values match with the same json type, case, trailing spaces and integer precision
     */
    #[DataProvider('providerExactContainsValues')]
    public function test_contains_compares_exact_values(mixed $value, array $expectedIds)
    {
        JsonArrayItem::create(['tags' => ['Mango', 'lime ', 7, 9007199254740993], 'data' => []]);

        // mariadb compares json numbers as doubles with a tolerance (documented known difference)
        $connectionName = config('database.default');
        if ($value === 9007199254740992 && config("database.connections.{$connectionName}.driver") === 'mariadb') {
            $expectedIds = [5];
        }

        $entityRequest = new EntityRequest(JsonArrayItem::class);
        $entityRequest->setFilter(new Condition('tags', ConditionOperator::Contains, [$value]));

        $this->assertEquals($expectedIds, EloquentBuilderFactory::fromEntityRequest($entityRequest)->pluck('id')->all());
    }

    public function test_contains_on_table_named_like_the_values_alias()
    {
        Schema::dropIfExists('needle');
        Schema::create('needle', function (Blueprint $table) {
            $table->id();
            $table->json('value');
        });
        Needle::create(['value' => ['apple']]);
        Needle::create(['value' => ['kiwi']]);

        $ids = EloquentBuilderFactory::fromInputs(
            ['filter' => ['type' => 'condition', 'property' => 'value', 'operator' => 'contains', 'value' => ['apple']]],
            Needle::class,
        )->pluck('id')->all();

        $this->assertEquals([1], $ids);
    }

    public static function providerNonSqliteContains(): array
    {
        return [
            [PgsqlJsonArrayItem::class, ConditionOperator::Contains, 'select * from "json_array_items" where ("json_array_items"."tags")::jsonb @> ? order by "id" asc'],
            [PgsqlJsonArrayItem::class, ConditionOperator::NotContains, 'select * from "json_array_items" where not ("json_array_items"."tags")::jsonb @> ? order by "id" asc'],
            [MysqlJsonArrayItem::class, ConditionOperator::Contains, 'select * from `json_array_items` where json_contains(`json_array_items`.`tags`, ?) order by `id` asc'],
            [MysqlJsonArrayItem::class, ConditionOperator::NotContains, 'select * from `json_array_items` where not json_contains(`json_array_items`.`tags`, ?) order by `id` asc'],
        ];
    }

    /**
     * other drivers support lists natively, the list is sent as a single json binding
     */
    #[DataProvider('providerNonSqliteContains')]
    public function test_contains_on_other_drivers_uses_laravel_json_contains(string $modelClass, ConditionOperator $operator, string $expectedSql)
    {
        $entityRequest = new EntityRequest($modelClass);
        $entityRequest->setFilter(new Condition('tags', $operator, ['apple', 'orange']));

        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $this->assertEquals($expectedSql, $query->toSql());
        $this->assertEquals(['["apple","orange"]'], $query->getBindings());
    }

    /**
     * sql server compares each value with its json type, the list is sent as a single json binding
     */
    public function test_contains_on_sqlsrv_compares_typed_values()
    {
        AliasCounter::reset();
        $entityRequest = new EntityRequest(SqlsrvJsonArrayItem::class);
        $entityRequest->setFilter(new Condition('tags', ConditionOperator::NotContains, ['apple', 'orange']));

        $query = EloquentBuilderFactory::fromEntityRequest($entityRequest);

        $expectedSql = 'select * from [json_array_items] where exists (select * from openjson(?) as alias_needle_1 where not exists '
            .'(select * from openjson([json_array_items].[tags]) as alias_item_2 where '
            .$this->getSqlServerSameJsonValue('alias_item_2', 'alias_needle_1').')) order by [id] asc';
        $this->assertEquals($expectedSql, $query->toSql());
        $this->assertEquals(['["apple","orange"]'], $query->getBindings());
    }

    /**
     * property names built in code skip the importer checks
     */
    public function test_contains_on_sqlsrv_escapes_quotes_of_json_path()
    {
        $entityRequest = new EntityRequest(SqlsrvJsonArrayItem::class);
        $entityRequest->setFilter(new EntityCondition('data', EntityConditionOperator::Has, new Condition("o'clock", ConditionOperator::Contains, ['a'])));

        $sql = EloquentBuilderFactory::fromEntityRequest($entityRequest)->toSql();

        $this->assertStringContainsString("openjson([json_array_items].[data], '$.\"o''clock\"')", $sql);
    }
}
