<?php

namespace Tests\Feature\Feature;

use App\Enums\Fruit;
use App\Enums\NotBacked;
use App\Enums\Status;
use App\Models\User;
use Closure;
use Comhon\EntityRequester\Commands\MakeModelSchema;
use Comhon\EntityRequester\Facades\EntityRequester;
use Comhon\ModelResolverContract\ModelResolverInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\AsFluent;
use Illuminate\Database\Eloquent\Casts\AsHtmlString;
use Illuminate\Database\Eloquent\Casts\AsUri;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\Models\SecondaryConnectionUser;
use Tests\Models\TimestampCastEvent;
use Tests\TestCase;

class MakeModelSchemaCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $entitiesDir = base_path('schemas'.DIRECTORY_SEPARATOR.'entities');
        if (file_exists($entitiesDir)) {
            File::deleteDirectory($entitiesDir);
        }
        $requestDir = base_path('schemas'.DIRECTORY_SEPARATOR.'requests');
        if (file_exists($requestDir)) {
            File::deleteDirectory($requestDir);
        }
        $enumDir = base_path('schemas'.DIRECTORY_SEPARATOR.'enums');
        if (file_exists($enumDir)) {
            File::deleteDirectory($enumDir);
        }

        config([
            'entity-requester.entity_schema_directory' => $entitiesDir,
            'entity-requester.request_schema_directory' => $requestDir,
            'entity-requester.enum_schema_directory' => $enumDir,
        ]);
    }

    private function getEntitySchemaPath(string $filename): string
    {
        return EntityRequester::getEntitySchemaDirectory().DIRECTORY_SEPARATOR.$filename;
    }

    private function getRequestSchemaPath(string $filename): string
    {
        return EntityRequester::getRequestSchemaDirectory().DIRECTORY_SEPARATOR.$filename;
    }

    private function getEnumSchemaPath(string $filename): string
    {
        return EntityRequester::getEnumSchemaDirectory().DIRECTORY_SEPARATOR.$filename;
    }

    private function getExpectedEntitySchemaPath(string $fileName)
    {
        $filePath = $this->getDataFilePath('schemas/entities/'.$fileName);
        if (! class_exists(Scope::class)) {
            $schema = json_decode(file_get_contents($filePath), true);
            $schema['scopes'] = collect($schema['scopes'])->filter(
                fn ($scope) => ! is_array($scope) || $scope['id'] != 'age'
            )->values();
            $filePath = tempnam(sys_get_temp_dir(), 'schema-');
            file_put_contents($filePath, json_encode($schema, JSON_PRETTY_PRINT));
        }

        return $filePath;
    }

    private function getExpectedRequestSchemaPath(string $fileName)
    {
        $filePath = $this->getDataFilePath('schemas/requests/'.$fileName);
        if (! class_exists(Scope::class)) {
            $requestSchema = json_decode(file_get_contents($filePath), true);
            $requestSchema['filtrable']['scopes'] = collect($requestSchema['filtrable']['scopes'])->filter(
                fn ($scopeId) => $scopeId != 'age'
            )->values();
            $filePath = tempnam(sys_get_temp_dir(), 'schema-');
            file_put_contents($filePath, json_encode($requestSchema, JSON_PRETTY_PRINT));
        }

        return $filePath;
    }

    private function getDataFilePath(string $fileName)
    {
        $fileName = str_replace('/', DIRECTORY_SEPARATOR, $fileName);

        return dirname(__DIR__).DIRECTORY_SEPARATOR.'Data'.DIRECTORY_SEPARATOR.$fileName;
    }

    private function toJsonSchemaPart($array, $indentCount): string
    {
        return str_replace(
            PHP_EOL,
            PHP_EOL.str_pad('', $indentCount),
            json_encode($array, JSON_PRETTY_PRINT)
        );
    }

    private function callMakeModelSchemaCommand(string $model, array $options = [], bool $pretty = true)
    {
        if (! isset($options['--filtrable'])) {
            $options['--filtrable'] = 'none';
        }
        if (! isset($options['--sortable'])) {
            $options['--sortable'] = 'none';
        }
        if (! isset($options['--scopable'])) {
            $options['--scopable'] = 'none';
        }
        if ($pretty) {
            $options['--pretty'] = true;
        }
        Artisan::call('entity-requester:make-model-schema', [
            'model' => $model,
            ...$options,
        ]);
    }

    private function copyUserSchemaFiles()
    {
        mkdir(EntityRequester::getEntitySchemaDirectory(), recursive: true);
        copy(
            $this->getDataFilePath('schemas/entities/user-partial.json'),
            $this->getEntitySchemaPath('user.json')
        );
        copy(
            $this->getDataFilePath('schemas/entities/user.lock'),
            $this->getEntitySchemaPath('user.lock')
        );

        mkdir(EntityRequester::getRequestSchemaDirectory(), recursive: true);
        copy(
            $this->getDataFilePath('schemas/requests/user-partial.json'),
            $this->getRequestSchemaPath('user.json')
        );
        copy(
            $this->getDataFilePath('schemas/requests/user.lock'),
            $this->getRequestSchemaPath('user.lock')
        );
    }

    public function assertSchemaStringEqualsSchemaString(string $schema1, string $schema2)
    {
        $schemas = [
            json_decode($schema1, true),
            json_decode($schema2, true),
        ];

        // table colums are not always retrieve in the same order
        // so properties order may vary and create a false negative
        // so we reorder all properties by id
        foreach ($schemas as &$schema) {
            if (isset($schema['properties'])) {
                $schema['properties'] = collect($schema['properties'])->sortBy('id')->values()->all();
            }
            if (isset($schema['filtrable']['properties'])) {
                $schema['filtrable']['properties'] = collect($schema['filtrable']['properties'])->sort()->values()->all();
            }
            if (isset($schema['sortable'])) {
                $schema['sortable'] = collect($schema['sortable'])->sort()->values()->all();
            }
        }
        $this->assertEquals($schemas[0], $schemas[1]);
    }

    public function assertSchemaStringEqualsSchemaFile(string $path, string $schema)
    {
        $this->assertSchemaStringEqualsSchemaString(
            file_get_contents($path),
            $schema,
        );
    }

    public function assertSchemaFileEqualsSchemaFile(string $path1, string $path2)
    {
        $this->assertSchemaStringEqualsSchemaString(
            file_get_contents($path1),
            file_get_contents($path2),
        );
    }

    public function test_filtrable_and_sortable_prompting()
    {
        $this->artisan('entity-requester:make-model-schema', ['model' => 'User'])
            ->expectsQuestion('Which properties should be filtrable ?', 'foo')
            ->expectsQuestion('Which properties should be filtrable ?', 'none')
            ->expectsQuestion('Which scope should be filtrable ?', 'foo')
            ->expectsQuestion('Which scope should be filtrable ?', 'none')
            ->expectsQuestion('Which properties should be sortable ?', 'foo')
            ->expectsQuestion('Which properties should be sortable ?', 'none')
            ->assertExitCode(0);
    }

    #[DataProvider('providerBoolean')]
    public function test_create_model_schema_success($pretty)
    {
        $this->callMakeModelSchemaCommand('User', [], $pretty);

        $this->assertFileExists($this->getEntitySchemaPath('user.json'));
        $json = file_get_contents($this->getEntitySchemaPath('user.json'));
        $this->assertEquals($pretty, str_contains($json, "\n"));
        $this->assertSchemaStringEqualsSchemaFile($this->getExpectedEntitySchemaPath('user.json'), $json);

        $this->assertFileExists($this->getRequestSchemaPath('user.json'));
        $json = file_get_contents($this->getRequestSchemaPath('user.json'));
        $this->assertEquals($pretty, str_contains($json, "\n"));
        $this->assertSchemaStringEqualsSchemaFile($this->getExpectedRequestSchemaPath('user.json'), $json);

        $this->assertFileExists($this->getEnumSchemaPath('fruit.json'));
        $json = file_get_contents($this->getEnumSchemaPath('fruit.json'));
        $this->assertEquals($pretty, str_contains($json, "\n"));
        $this->assertSchemaStringEqualsSchemaFile($this->getDataFilePath('schemas/enums/fruit.json'), $json);

        $this->assertFileExists($this->getEnumSchemaPath('status.json'));
        $json = file_get_contents($this->getEnumSchemaPath('status.json'));
        $this->assertEquals($pretty, str_contains($json, "\n"));
        $this->assertSchemaStringEqualsSchemaFile($this->getDataFilePath('schemas/enums/status.json'), $json);
    }

    public function test_create_model_schema_full_name_space_success()
    {
        $this->callMakeModelSchemaCommand(User::class);
        $this->assertFileExists($this->getEntitySchemaPath('user.json'));
    }

    public function test_create_model_schema_failure_no_public_name()
    {
        $this->expectExceptionMessage('unique name is not defined for App\Models\NoPublicName');
        $this->callMakeModelSchemaCommand('NoPublicName');
    }

    public function test_create_model_schema_failure_model_not_found()
    {
        $this->expectExceptionMessage('model foo not found');
        $this->callMakeModelSchemaCommand('foo');
    }

    public function test_create_model_schema_with_visible_hidden_properties_success()
    {
        $this->callMakeModelSchemaCommand('Visible');

        $this->assertFileExists($this->getEntitySchemaPath('visible.json'));
        $json = file_get_contents($this->getEntitySchemaPath('visible.json'));

        $expected = <<<'EOT'
            {
                "id": "visible",
                "name": "visible",
                "properties": [
                    {
                        "id": "visible",
                        "type": "string",
                        "nullable": false
                    }
                ],
                "unique_identifier": "id",
                "primary_identifiers": null,
                "scopes": []
            }
            EOT;

        $this->assertSchemaStringEqualsSchemaString($expected, $json);
    }

    public function test_create_model_schema_with_morph_to_relation_success()
    {
        $this->callMakeModelSchemaCommand('Purchase');

        $this->assertFileExists($this->getEntitySchemaPath('purchase.json'));
        $json = file_get_contents($this->getEntitySchemaPath('purchase.json'));

        $expected = <<<'EOT'
            {
                "id": "purchase",
                "name": "purchase",
                "properties": [
                    {
                        "id": "id",
                        "type": "integer",
                        "nullable": false
                    },
                    {
                        "id": "amount",
                        "type": "integer",
                        "nullable": false
                    },
                    {
                        "id": "buyer_id",
                        "type": "integer",
                        "nullable": false
                    },
                    {
                        "id": "buyer_type",
                        "type": "string",
                        "nullable": false
                    },
                    {
                        "id": "buyer",
                        "type": "relationship",
                        "relationship_type": "morph_to",
                        "morph_type": "buyer_type",
                        "foreign_key": "buyer_id",
                        "entities": []
                    },
                    {
                        "id": "tags",
                        "type": "relationship",
                        "relationship_type": "morph_to_many",
                        "entity": "tag"
                    }
                ],
                "unique_identifier": "id",
                "primary_identifiers": null,
                "scopes": [
                    {
                        "id": "expensive",
                        "parameters": []
                    }
                ]
            }
            EOT;

        $this->assertSchemaStringEqualsSchemaString($expected, $json);
    }

    #[DataProvider('providerFiltrableOptions')]
    public function test_create_model_schema_filtrable_option($option, $expectedFiltrable)
    {
        $this->callMakeModelSchemaCommand(User::class, ['--filtrable' => $option]);
        $this->assertFileExists($this->getRequestSchemaPath('user.json'));
        $json = file_get_contents($this->getRequestSchemaPath('user.json'));

        $expected = str_replace(
            '"properties": []',
            '"properties": '.$this->toJsonSchemaPart($expectedFiltrable, 12),
            file_get_contents($this->getExpectedRequestSchemaPath('user.json')),
        );

        $this->assertSchemaStringEqualsSchemaString($expected, $json);
    }

    public static function providerFiltrableOptions()
    {
        return [
            [
                'none',
                [],
            ],
            [
                'all',
                [
                    'id',
                    'email',
                    'password',
                    'name',
                    'first_name',
                    'preferred_locale',
                    'birth_date',
                    'birth_day',
                    'birth_hour',
                    'age',
                    'score',
                    'comment',
                    'status',
                    'favorite_fruits',
                    'metadata',
                    'has_consumer_ability',
                    'email_verified_at',
                    'parent_id',
                    'posts',
                    'friends',
                    'purchases',
                    'childrenPosts',
                ],
            ],
            [
                'attributes',
                [
                    'id',
                    'email',
                    'password',
                    'name',
                    'first_name',
                    'preferred_locale',
                    'birth_date',
                    'birth_day',
                    'birth_hour',
                    'age',
                    'score',
                    'comment',
                    'status',
                    'favorite_fruits',
                    'metadata',
                    'has_consumer_ability',
                    'email_verified_at',
                    'parent_id',
                ],
            ],
            [
                'model',
                [
                    'id',
                    'name',
                    'posts',
                ],
            ],
        ];
    }

    #[DataProvider('providerSortableOptions')]
    public function test_create_model_schema_sortable_option($option, $expectedSortable)
    {
        $this->callMakeModelSchemaCommand(User::class, ['--sortable' => $option]);
        $this->assertFileExists($this->getRequestSchemaPath('user.json'));
        $json = file_get_contents($this->getRequestSchemaPath('user.json'));

        $expected = str_replace(
            '"sortable": []',
            '"sortable": '.$this->toJsonSchemaPart($expectedSortable, 8),
            file_get_contents($this->getExpectedRequestSchemaPath('user.json')),
        );

        $this->assertSchemaStringEqualsSchemaString($expected, $json);
    }

    public static function providerSortableOptions()
    {
        return [
            [
                'none',
                [],
            ],
            [
                'all',
                [
                    'id',
                    'email',
                    'password',
                    'name',
                    'first_name',
                    'preferred_locale',
                    'birth_date',
                    'birth_day',
                    'birth_hour',
                    'age',
                    'score',
                    'comment',
                    'status',
                    'favorite_fruits',
                    'metadata',
                    'has_consumer_ability',
                    'email_verified_at',
                    'parent_id',
                    'posts',
                    'friends',
                    'purchases',
                    'childrenPosts',
                ],
            ],
            [
                'attributes',
                [
                    'id',
                    'email',
                    'password',
                    'name',
                    'first_name',
                    'preferred_locale',
                    'birth_date',
                    'birth_day',
                    'birth_hour',
                    'age',
                    'score',
                    'comment',
                    'status',
                    'favorite_fruits',
                    'metadata',
                    'has_consumer_ability',
                    'email_verified_at',
                    'parent_id',
                ],
            ],
            [
                'model',
                [
                    'id',
                    'name',
                ],
            ],
        ];
    }

    #[DataProvider('providerScopableOptions')]
    public function test_create_model_schema_scopable_option($option, $expectedScopable)
    {
        $this->callMakeModelSchemaCommand(User::class, ['--scopable' => $option]);
        $this->assertFileExists($this->getRequestSchemaPath('user.json'));
        $json = file_get_contents($this->getRequestSchemaPath('user.json'));

        if (! class_exists(Scope::class)) {
            $expectedScopable = collect($expectedScopable)->filter(
                fn ($scopeId) => $scopeId != 'age'
            )->values();
        }

        $expected = str_replace(
            '"scopes": []',
            '"scopes": '.$this->toJsonSchemaPart($expectedScopable, 8),
            file_get_contents($this->getExpectedRequestSchemaPath('user.json')),
        );

        $this->assertSchemaStringEqualsSchemaString($expected, $json);
    }

    public static function providerScopableOptions()
    {
        return [
            [
                'none',
                [],
            ],
            [
                'all',
                [
                    'validated',
                    'age',
                    'bool',
                    'carbon',
                    'dateTime',
                    'foo',
                    'resolvable',
                ],
            ],
            [
                'model',
                [
                    'foo',
                    'bool',
                ],
            ],
        ];
    }

    #[DataProvider('providerBoolean')]
    public function test_update_model_schema_success($fresh)
    {
        $this->copyUserSchemaFiles();
        $this->callMakeModelSchemaCommand(User::class, [
            '--filtrable' => $fresh ? 'none' : 'all',
            '--sortable' => $fresh ? 'none' : 'all',
            '--scopable' => $fresh ? 'none' : 'all',
            ...($fresh ? ['--fresh' => true] : []),
        ]);
        $this->assertFileExists($this->getEntitySchemaPath('user.json'));

        $filename = $fresh ? 'user.json' : 'user-updated-all.json';

        $this->assertSchemaFileEqualsSchemaFile(
            $this->getExpectedEntitySchemaPath($filename),
            $this->getEntitySchemaPath('user.json')
        );

        $this->assertSchemaFileEqualsSchemaFile(
            $this->getExpectedRequestSchemaPath($filename),
            $this->getRequestSchemaPath('user.json')
        );
    }

    public function test_update_model_schema_keep_existing_locked_success()
    {
        $this->copyUserSchemaFiles();
        $this->callMakeModelSchemaCommand(User::class, [
            '--filtrable' => 'model',
            '--sortable' => 'model',
            '--scopable' => 'model',
        ]);
        $this->assertFileExists($this->getEntitySchemaPath('user.json'));

        $filename = 'user-updated-model.json';

        $this->assertSchemaFileEqualsSchemaFile(
            $this->getExpectedEntitySchemaPath($filename),
            $this->getEntitySchemaPath('user.json')
        );
        $this->assertSchemaFileEqualsSchemaFile(
            $this->getExpectedRequestSchemaPath($filename),
            $this->getRequestSchemaPath('user.json')
        );
    }

    public function test_mismatching_schema_id()
    {
        $command = new MakeModelSchema;
        $reflection = new ReflectionClass($command);
        $method = $reflection->getMethod('saveFile');
        $method->setAccessible(true);

        $property = $reflection->getProperty('modelResolver');
        $property->setAccessible(true);
        $property->setValue($command, app(ModelResolverInterface::class));

        $this->expectExceptionMessage("mismatching 'id' and model unique name on entity schema");
        $method->invoke($command, new User, ['id' => 'foo'], ['id' => 'user'], []);
    }

    public function test_mismatching_request_schema_id()
    {
        $command = new MakeModelSchema;
        $reflection = new ReflectionClass($command);
        $method = $reflection->getMethod('saveFile');
        $method->setAccessible(true);

        $property = $reflection->getProperty('modelResolver');
        $property->setAccessible(true);
        $property->setValue($command, app(ModelResolverInterface::class));

        $this->expectExceptionMessage("mismatching 'id' and model unique name on request schema");
        $method->invoke($command, new User, ['id' => 'user'], ['id' => 'foo'], []);
    }

    private function createSecondaryTable(string $name, Closure $columns): void
    {
        config(['database.connections.secondary' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('secondary')->create($name, $columns);
    }

    public function test_create_model_schema_reads_columns_from_model_connection()
    {
        $this->createSecondaryTable('users', function (Blueprint $table) {
            $table->id();
            $table->string('label')->nullable();
        });
        app(ModelResolverInterface::class)->bind('secondary-user', SecondaryConnectionUser::class);

        $this->callMakeModelSchemaCommand(SecondaryConnectionUser::class);

        $schema = json_decode(file_get_contents($this->getEntitySchemaPath('secondary-user.json')), true);
        $this->assertEquals([
            ['id' => 'id', 'type' => 'integer', 'nullable' => false],
            ['id' => 'label', 'type' => 'string', 'nullable' => true],
        ], $schema['properties']);
    }

    public function test_create_model_schema_timestamp_cast_uses_column_type()
    {
        $this->createSecondaryTable('events', function (Blueprint $table) {
            $table->id();
            $table->dateTime('published_at');
        });
        app(ModelResolverInterface::class)->bind('timestamp-cast-event', TimestampCastEvent::class);

        $this->callMakeModelSchemaCommand(TimestampCastEvent::class);

        $schema = json_decode(file_get_contents($this->getEntitySchemaPath('timestamp-cast-event.json')), true);
        $this->assertEquals(
            ['id' => 'published_at', 'type' => 'datetime', 'nullable' => false],
            $schema['properties'][1],
        );
    }

    #[DataProvider('provider_cast_types')]
    public function test_cast_types($castType, $expect)
    {
        $command = new MakeModelSchema;
        $reflection = new ReflectionClass($command);
        $method = $reflection->getMethod('getTypeInfosFromCast');
        $method->setAccessible(true);

        $property = $reflection->getProperty('modelResolver');
        $property->setAccessible(true);
        $property->setValue($command, app(ModelResolverInterface::class));

        $typeInfos = $method->invoke($command, $castType);
        $this->assertEquals($expect, $typeInfos);
    }

    public static function provider_cast_types()
    {
        return [
            [AsArrayObject::class, ['type' => 'array']],
            ['array', ['type' => 'array']],
            ['collection', ['type' => 'array']],
            ['date', ['type' => 'date']],
            ['datetime', ['type' => 'datetime']],
            ['immutable_date', ['type' => 'date']],
            ['immutable_datetime', ['type' => 'datetime']],
            ['float', ['type' => 'float']],
            ['double', ['type' => 'float']],
            ['real', ['type' => 'float']],
            ['integer', ['type' => 'integer']],
            ['datetime:Y-m-d H:i', ['type' => 'datetime']],
            ['immutable_datetime:Y-m-d H:i', ['type' => 'datetime']],
            ['date:Y-m-d', ['type' => 'date']],
            ['immutable_date:Y-m-d', ['type' => 'date']],
            ['decimal:2', ['type' => 'float']],
            [AsCollection::class, ['type' => 'array']],
            [AsCollection::class.':'.Collection::class, ['type' => 'array']],
            [AsFluent::class, ['type' => 'object']],
            [AsHtmlString::class, ['type' => 'string']],
            [AsUri::class, ['type' => 'string']],
            [AsEnumArrayObject::class.':'.Fruit::class, ['type' => 'array', 'items' => ['type' => 'string', 'enum' => 'fruit']]],
            [AsEnumCollection::class.':'.Fruit::class, ['type' => 'array', 'items' => ['type' => 'string', 'enum' => 'fruit']]],
            ['unknown', ['type' => null]],
        ];
    }

    public function test_enum_collection_cast_without_enum()
    {
        $this->expectExceptionMessage("cast '".AsEnumCollection::class."' requires an enum class argument");
        $this->invokeCommandMethod('getTypeInfosFromCast', AsEnumCollection::class);
    }

    #[DataProvider('provider_database_types')]
    public function test_database_types($databaseType, $expect)
    {
        $this->assertEquals(['type' => $expect], $this->invokeCommandMethod('getTypeInfosFromDatabase', $databaseType));
    }

    public static function provider_database_types()
    {
        return [
            ['decimal', 'float'],
            ['numeric', 'float'],
            ['uuid', 'string'],
            ['enum', 'string'],
            ['year', 'integer'],
            ['varchar', 'string'],
            ['int4', 'integer'],
            ['float8', 'float'],
            ['timestamp', 'datetime'],
            ['bool', 'boolean'],
            ['blob', null],
        ];
    }

    public function test_cast_type_enum()
    {
        $command = new MakeModelSchema;
        $reflection = new ReflectionClass($command);
        $method = $reflection->getMethod('getTypeInfosFromCast');
        $method->setAccessible(true);

        $property = $reflection->getProperty('modelResolver');
        $property->setAccessible(true);
        $property->setValue($command, app(ModelResolverInterface::class));

        $typeInfos = $method->invoke($command, Status::class);

        $this->assertEquals(
            ['type' => 'integer', 'enum' => 'status'],
            $typeInfos
        );

        $enumSchemas = $reflection->getProperty('enumSchemas')->getValue($command);
        $this->assertCount(1, $enumSchemas);
        $this->assertEquals(
            [
                'id' => 'status',
                'type' => 'integer',
                'cases' => [
                    ['id' => 1, 'name' => 'pending'],
                    ['id' => 2, 'name' => 'approved'],
                    ['id' => 3, 'name' => 'rejected'],
                ],
            ],
            $enumSchemas[Status::class]
        );
    }

    public function test_invalid_resolver()
    {
        MakeModelSchema::registerColumnTypeResolver(fn () => 'foo');

        $this->expectExceptionMessage('Closure registered through registerColumnTypeResolver must return an array or null');
        $this->callMakeModelSchemaCommand('User', []);
    }

    private function invokeCommandMethod(string $name, mixed ...$args): mixed
    {
        $command = new MakeModelSchema;
        $reflection = new ReflectionClass($command);
        $reflection->getProperty('modelResolver')->setValue($command, app(ModelResolverInterface::class));

        return $reflection->getMethod($name)->invoke($command, ...$args);
    }

    public function test_read_unreadable_json_file()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unable to read file');
        @$this->invokeCommandMethod('readJsonFile', __DIR__.'/not-existing.json');
    }

    public function test_read_invalid_json_file()
    {
        $path = tempnam(sys_get_temp_dir(), 'schema');
        file_put_contents($path, 'not json');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('invalid json in file');
            $this->invokeCommandMethod('readJsonFile', $path);
        } finally {
            unlink($path);
        }
    }

    public function test_cast_type_not_backed_enum()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("enum 'App\\Enums\\NotBacked' must be backed");
        $this->invokeCommandMethod('getEnumSchema', NotBacked::class);
    }
}
