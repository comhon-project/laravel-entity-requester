<?php

namespace Tests\Feature;

use Comhon\EntityRequester\DTOs\Condition;
use Comhon\EntityRequester\DTOs\EntityRequest;
use Comhon\EntityRequester\Enums\ConditionOperator;
use Comhon\EntityRequester\Facades\EloquentBuilderFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Models\JsonArrayItem;
use Tests\TestCase;

class JsonHasKeyTest extends TestCase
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

        $rows = [
            ['address' => ['city' => 'Lyon'], 'tags' => [['name' => 'a'], ['name' => 'b']]],
            ['address' => new stdClass, 'tags' => [['label' => 'x']]],
            ['tags' => []],
            ['tags' => null],
        ];
        foreach ($rows as $data) {
            JsonArrayItem::create(['tags' => [], 'data' => $data]);
        }
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('json_array_items');

        parent::tearDown();
    }

    public static function providerKeyPaths(): array
    {
        return [
            ['address', [1, 2], [3, 4]],
            ['address->city', [1], [2, 3, 4]],
            ['tags[0]', [1, 2], [3, 4]],
            ['tags[1]', [1], [2, 3, 4]],
            ['tags[0]->name', [1], [2, 3, 4]],
            ['tags[1]->name', [1], [2, 3, 4]],
            ['tags[0]->label', [2], [1, 3, 4]],
        ];
    }

    #[DataProvider('providerKeyPaths')]
    public function test_has_key_path(string $path, array $hasKeyIds, array $hasNotKeyIds)
    {
        // known difference: mysql and mariadb treat a null value as a one-element array for a trailing index
        if ($path === 'tags[0]' && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'])) {
            $hasKeyIds = [1, 2, 4];
            $hasNotKeyIds = [3];
        }

        foreach (['has_key' => $hasKeyIds, 'has_not_key' => $hasNotKeyIds] as $operator => $expectedIds) {
            $ids = EloquentBuilderFactory::fromInputs(
                ['filter' => ['type' => 'condition', 'property' => 'data', 'operator' => $operator, 'value' => $path]],
                JsonArrayItem::class,
            )->pluck('id')->all();

            $this->assertEquals($expectedIds, $ids, "$operator $path");
        }
    }

    public static function providerInvalidKeyPaths(): array
    {
        return [[ConditionOperator::HasKey, ''], [ConditionOperator::HasNotKey, null]];
    }

    #[DataProvider('providerInvalidKeyPaths')]
    public function test_has_key_with_invalid_path_built_in_code_throws(ConditionOperator $operator, ?string $path)
    {
        $entityRequest = new EntityRequest(JsonArrayItem::class);
        $entityRequest->setFilter(new Condition('data', $operator, $path));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("value of '{$operator->value}' condition must be a json key path");

        EloquentBuilderFactory::fromEntityRequest($entityRequest);
    }
}
