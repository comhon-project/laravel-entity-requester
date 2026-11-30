<?php

namespace Comhon\EntityRequester\Commands;

use BackedEnum;
use Carbon\Carbon;
use Comhon\EntityRequester\Facades\EntityRequester;
use Comhon\ModelResolverContract\ModelResolverInterface;
use DateTime;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Casts\AsStringable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use UnitEnum;

class MakeModelSchema extends Command
{
    private static ?\Closure $columnTypeResolver = null;

    private static ?\Closure $castTypeResolver = null;

    private static ?\Closure $paramTypeResolver = null;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'entity-requester:make-model-schema
                            {model}
                            {--filtrable= : properties that should be filtrable (all, attributes, none, model) }
                            {--scopable= : scopes that should be filtrable (all, none, model) }
                            {--sortable= : properties that should be sortable (attributes, none, model) }
                            {--pretty : serialize json with whitespace and line breaks }
                            {--fresh : only for existing schemas. if specified, overwrite existing schema with a fresh one, otherwise only apply needed updates}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'generate a model schema';

    private ModelResolverInterface $modelResolver;

    /**
     * enum schemas collected while generating the model schema, saved alongside it
     *
     * @var array<class-string<UnitEnum>, array<string, mixed>>
     */
    private array $enumSchemas = [];

    public static function registerColumnTypeResolver(\Closure $resolver): void
    {
        self::$columnTypeResolver = static::getResolverClosure($resolver, __FUNCTION__);
    }

    public static function registerCastTypeResolver(\Closure $resolver): void
    {
        self::$castTypeResolver = static::getResolverClosure($resolver, __FUNCTION__);
    }

    public static function registerParamTypeResolver(\Closure $resolver): void
    {
        self::$paramTypeResolver = static::getResolverClosure($resolver, __FUNCTION__);
    }

    public static function getResolverClosure(\Closure $resolver, string $function): \Closure
    {
        return function (...$params) use ($resolver, $function) {
            $return = $resolver(...$params);

            if ($return !== null && ! is_array($return)) {
                throw new LogicException("Closure registered through $function must return an array or null");
            }

            return $return;
        };
    }

    /**
     * Execute the console command.
     */
    public function handle(ModelResolverInterface $modelResolver): void
    {
        $this->modelResolver = $modelResolver;
        $modelInput = $this->argument('model');
        $fresh = $this->option('fresh');
        $modelClass = null;

        if (str_contains($modelInput, '\\') && class_exists($modelInput)) {
            $modelClass = $modelInput;
        } elseif (class_exists($class = 'App\Models\\'.$modelInput)) {
            $modelClass = $class;
        } elseif (class_exists($class = 'App\\'.$modelInput)) {
            $modelClass = $class;
        }
        if (! $modelClass) {
            throw new InvalidArgumentException("model $modelInput not found");
        }

        $allowedPropOptions = ['none', 'attributes', 'all', 'model'];
        $filtrable = $this->getRequestOption('filtrable', $allowedPropOptions);

        $allowedScopeOptions = ['none', 'all', 'model'];
        $scopable = $this->getRequestOption('scopable', $allowedScopeOptions);

        $sortable = $this->getRequestOption('sortable', $allowedPropOptions);

        /** @var Model $model */
        $model = new $modelClass;

        $entitySchema = $this->initSchema($model, $fresh);
        $requestSchema = $this->initRequestSchema($model, $fresh);
        $this->enumSchemas = [];

        // Locked properties, scopes, filters, and sorts are skipped:
        // - If the element is present in the existing schema, it must remain unchanged in the updated schema.
        // - If the element is absent in the existing schema, it must remain absent in the updated schema.
        $entitySchemaLock = $this->initSchemaLock($model, $fresh);
        $requestSchemaLock = $this->initRequestSchemaLock($model, $fresh);

        $entitySchema['properties'] = $this->getProperties(
            $model,
            $entitySchema['properties'] ?? [],
            $entitySchemaLock['properties'] ?? [],
        );
        $entitySchema['scopes'] = $this->getModelScopes(
            $model,
            $entitySchema['scopes'] ?? [],
            $entitySchemaLock['scopes'] ?? [],
        );
        $requestSchema['filtrable']['properties'] = $this->getRequestProperties(
            $model,
            $filtrable,
            $entitySchema['properties'],
            $requestSchema['filtrable']['properties'] ?? [],
            $requestSchemaLock['filtrable']['properties'] ?? [],
            'filtrable',
        );
        $requestSchema['filtrable']['scopes'] = $this->getRequestScopes(
            $model,
            $scopable,
            $entitySchema['scopes'],
            $requestSchema['filtrable']['scopes'] ?? [],
            $requestSchemaLock['filtrable']['scopes'] ?? [],
        );
        $requestSchema['sortable'] = $this->getRequestProperties(
            $model,
            $sortable,
            $entitySchema['properties'],
            $requestSchema['sortable'] ?? [],
            $requestSchemaLock['sortable'] ?? [],
            'sortable',
        );

        $this->saveFile($model, $entitySchema, $requestSchema);
    }

    /**
     * @return array<string, mixed>
     */
    private function initSchema(Model $model, bool $fresh): array
    {
        $schema = [
            'id' => $this->getModelUniqueName($model),
            'name' => $this->getModelReadableName($model),
            'properties' => [],
            'unique_identifier' => $model->getKeyName(),
            'primary_identifiers' => $model->primaryIdentifiers ?? null,
            'scopes' => [],
        ];

        $schemaPath = $this->getEntitySchemaPath($model);
        if (! $fresh && file_exists($schemaPath)) {
            $schema = [
                ...$schema,
                ...$this->readJsonFile($schemaPath),
            ];
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function initRequestSchema(Model $model, bool $fresh): array
    {
        $schema = [
            'id' => $this->getModelUniqueName($model),
            'filtrable' => [
                'properties' => [],
                'scopes' => [],
            ],
            'sortable' => [],
        ];

        $schemaPath = $this->getRequestSchemaPath($model);
        if (! $fresh && file_exists($schemaPath)) {
            $schema = [
                ...$schema,
                ...$this->readJsonFile($schemaPath),
            ];
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function initSchemaLock(Model $model, bool $fresh): array
    {
        $lock = [
            'properties' => [],
        ];

        $lockPath = $this->getEntitySchemaLockPath($model);
        if (! $fresh && file_exists($lockPath)) {
            $lock = [
                ...$lock,
                ...$this->readJsonFile($lockPath),
            ];
        }

        return $lock;
    }

    /**
     * @return array<string, mixed>
     */
    private function initRequestSchemaLock(Model $model, bool $fresh): array
    {
        $lock = [
            'filtrable' => [
                'properties' => [],
                'scopes' => [],
            ],
            'sortable' => [],
        ];

        $lockPath = $this->getRequestSchemaLockPath($model);
        if (! $fresh && file_exists($lockPath)) {
            $lock = [
                ...$lock,
                ...$this->readJsonFile($lockPath),
            ];
        }

        return $lock;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonFile(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("unable to read file '$path'");
        }
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            throw new RuntimeException("invalid json in file '$path'");
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function getTypeInfosFromDatabase(string $databaseType): array
    {
        $typeInfos = ['type' => null];
        $columnType = strtolower($databaseType);

        $typeInfos['type'] = match (true) {
            str_contains($columnType, 'float') => 'float',
            str_contains($columnType, 'double') => 'float',
            str_contains($columnType, 'real') => 'float',
            str_contains($columnType, 'bool') => 'boolean',
            str_contains($columnType, 'char') => 'string',
            str_contains($columnType, 'text') => 'string',
            str_contains($columnType, 'datetime') => 'datetime',
            str_contains($columnType, 'timestamp') => 'datetime',
            str_contains($columnType, 'date') => 'date',
            str_contains($columnType, 'time') => 'time',
            str_contains($columnType, 'int') => 'integer',
            default => null
        };

        if (! isset($typeInfos['type']) && self::$columnTypeResolver) {
            $typeInfos = (self::$columnTypeResolver)($columnType) ?? $typeInfos;
        }

        return $typeInfos;
    }

    /**
     * @return array<string, mixed>
     */
    private function getTypeInfosFromCast(string $castType): array
    {
        $typeInfos = ['type' => null];

        if (str_contains($castType, AsEnumCollection::class)) {
            $typeInfos['type'] = 'array';
            $enumClass = explode(':', $castType)[1];
            $typeInfos['items'] = $this->getTypeInfosFromCast($enumClass);

            return $typeInfos;
        }

        if (enum_exists($castType)) {
            $enumSchema = $this->getEnumSchema($castType);
            $this->enumSchemas[$castType] = $enumSchema;
            $typeInfos['enum'] = $enumSchema['id'];
            $castType = $enumSchema['type'];
        }

        $typeInfos['type'] = match ($castType) {
            AsArrayObject::class => 'array',
            'array' => 'array',
            'collection' => 'array',
            'boolean' => 'boolean',
            'date' => 'date',
            'datetime' => 'datetime',
            'immutable_date' => 'date',
            'immutable_datetime' => 'datetime',
            'float' => 'float',
            'double' => 'float',
            'real' => 'float',
            'int' => 'integer',
            'integer' => 'integer',
            'object' => 'object',
            'timestamp' => 'timestamp',
            'string' => 'string',
            AsStringable::class => 'string',
            default => null
        };

        if (! isset($typeInfos['type'])) {
            $typeInfos['type'] = match (true) {
                str_contains($castType, AsCollection::class) => 'array',
                default => null
            };
        }

        if (! isset($typeInfos['type']) && self::$castTypeResolver) {
            $typeInfos = (self::$castTypeResolver)($castType) ?? $typeInfos;
        }

        return $typeInfos;
    }

    /**
     * @return array<string, mixed>
     */
    private function getTypeFromFunctionParameterType(\ReflectionParameter $parameter): array
    {
        $typeInfos = ['type' => null];

        if (! $parameter->getType() instanceof ReflectionNamedType) {
            return $typeInfos;
        }

        $paramType = $parameter->getType()->getName();

        if (enum_exists($paramType)) {
            $enumSchema = $this->getEnumSchema($paramType);
            $this->enumSchemas[$paramType] = $enumSchema;
            $typeInfos['enum'] = $enumSchema['id'];
            $paramType = $enumSchema['type'];
        }

        $typeInfos['type'] = match ($paramType) {
            'int' => 'integer',
            'float' => 'float',
            'bool' => 'boolean',
            'string' => 'string',
            Carbon::class => 'datetime',
            DateTime::class => 'datetime',
            default => null,
        };

        if (! isset($typeInfos['type']) && self::$paramTypeResolver) {
            $typeInfos = (self::$paramTypeResolver)($parameter) ?? $typeInfos;
        }

        return $typeInfos;
    }

    /**
     * @param  class-string<UnitEnum>  $enumClass
     * @return array<string, mixed>
     */
    private function getEnumSchema(string $enumClass): array
    {
        $uniqueName = $this->getUniqueName($enumClass);
        if (! is_subclass_of($enumClass, BackedEnum::class)) {
            throw new LogicException("enum '$enumClass' must be backed");
        }
        $backingType = (new ReflectionEnum($enumClass))->getBackingType();

        return [
            'id' => $uniqueName,
            'type' => match ($backingType?->getName()) {
                'string' => 'string',
                'int' => 'integer',
                default => throw new LogicException("unsupported backing type for enum '$enumClass'"),
            },
            'cases' => array_map(
                fn ($case) => ['id' => $case->value, 'name' => Str::snake($case->name, ' ')],
                $enumClass::cases(),
            ),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $existingProperties
     * @param  list<string>  $lockedProperties
     * @return list<array<string, mixed>>
     */
    private function getProperties(
        Model $model,
        array $existingProperties,
        array $lockedProperties,
    ): array {
        $properties = [];
        $lockedExistingProperties = collect($existingProperties)
            ->filter(fn ($property) => in_array($property['id'], $lockedProperties))
            ->keyBy('id');

        $casts = $model->getCasts();
        $columns = DB::select($this->getSelectColumnsQuery(
            $model->getTable(),
            DB::connection()->getDriverName()
        ));

        foreach ($columns as $column) {
            if (in_array($column->name, $lockedProperties)) {
                if (($locked = $lockedExistingProperties->pull($column->name)) !== null) {
                    $properties[] = $locked;
                }
            } elseif ($this->isVisibleProperty($model, $column->name)) {
                $castType = $casts[$column->name] ?? null;
                $typeInfos = $castType
                    ? $this->getTypeInfosFromCast($castType)
                    : $this->getTypeInfosFromDatabase($column->type);

                if (isset($typeInfos['type'])) {
                    $properties[] = [
                        'id' => $column->name,
                        ...$typeInfos,
                        'nullable' => ! $column->notnull,
                    ];
                }
            }
        }
        array_push(
            $properties,
            ...$lockedExistingProperties->filter(fn ($prop) => $prop['type'] != 'relationship')->values()
        );

        foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($this->isDeprecatedMethod($method)) {
                continue;
            }
            if ($method->getNumberOfParameters() === 0) {
                $returnType = $method->getReturnType();
                if ($returnType instanceof ReflectionNamedType && is_subclass_of($returnType->getName(), Relation::class)) {
                    $methodName = $method->getName();
                    if (in_array($methodName, $lockedProperties)) {
                        if (($locked = $lockedExistingProperties->pull($methodName)) !== null) {
                            $properties[] = $locked;
                        }
                    } elseif ($this->isVisibleProperty($model, $methodName)) {
                        $relation = $model->{$methodName}();
                        $property = [
                            'id' => $methodName,
                            'type' => 'relationship',
                            'relationship_type' => Str::snake((new ReflectionClass($relation))->getShortName()),
                        ];
                        if ($relation instanceof MorphTo) {
                            $property['morph_type'] = $relation->getMorphType();
                            $property['entities'] = [];
                        } else {
                            $property['entity'] = $this->getModelUniqueName($relation->getRelated());
                        }
                        if ($relation instanceof BelongsTo) {
                            $property['foreign_key'] = $relation->getForeignKeyName();
                        }
                        $properties[] = $property;
                    }
                }
            }
        }

        array_push(
            $properties,
            ...$lockedExistingProperties->filter(fn ($prop) => $prop['type'] == 'relationship')->values()
        );

        return $properties;
    }

    private function getSelectColumnsQuery(string $table, string $driver): string
    {
        return match ($driver) {
            'mysql' => <<<"EOT"
                SELECT
                    COLUMN_NAME as name,
                    DATA_TYPE as type,
                    CASE
                        WHEN IS_NULLABLE = 'YES' THEN 0
                        ELSE 1
                    END as notnull
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_NAME = '$table' AND TABLE_SCHEMA = DATABASE()
                EOT,
            'mariadb' => <<<"EOT"
                SELECT
                    COLUMN_NAME as name,
                    DATA_TYPE as type,
                    CASE
                        WHEN IS_NULLABLE = 'YES' THEN 0
                        ELSE 1
                    END as notnull
                FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_NAME = '$table' AND TABLE_SCHEMA = DATABASE()
                EOT,
            'pgsql' => <<<"EOT"
                SELECT
                    column_name AS name,
                    data_type AS type, 
                    CASE
                        WHEN is_nullable = 'YES' THEN 0
                        ELSE 1
                    END as notnull
                FROM information_schema.columns
                WHERE table_name = '$table'
                EOT,
            'sqlite' => "PRAGMA table_info($table)",
            default => throw new LogicException("not supported driver '$driver'")
        };
    }

    private function isVisibleProperty(Model $model, string $property): bool
    {
        return ! in_array($property, $model->getHidden())
            && (empty($model->getVisible()) || in_array($property, $model->getVisible()));
    }

    /**
     * @param  list<array<string, mixed>|string>  $existingScopes
     * @param  list<string>  $lockedScopes
     * @return list<array<string, mixed>|string>
     */
    private function getModelScopes(
        Model $model,
        array $existingScopes,
        array $lockedScopes,
    ): array {
        $scopes = [];
        $lockedExistingScopes = collect($existingScopes)
            ->keyBy(fn ($scope): string => is_array($scope) ? $scope['id'] : $scope)
            ->filter(fn ($scope, $key) => in_array($key, $lockedScopes));

        foreach ($this->getScopeMethods($model) as $method) {
            $methodName = $method->getName();
            $scopeName = $model->hasNamedScope($methodName)
                ? $methodName
                : lcfirst(substr($methodName, strlen('scope')));

            if (in_array($scopeName, $lockedScopes)) {
                if (($locked = $lockedExistingScopes->pull($scopeName)) !== null) {
                    $scopes[] = $locked;
                }
            } else {
                $usable = true;
                $parameters = [];
                $methodParameters = $method->getParameters();
                array_shift($methodParameters); // remove query builder parameter
                foreach ($methodParameters as $methodParameter) {
                    $typeInfos = $this->getTypeFromFunctionParameterType($methodParameter);
                    if (! isset($typeInfos['type'])) {
                        $usable = false;
                        break;
                    }
                    $parameters[] = [
                        'id' => $methodParameter->getName(),
                        'name' => Str::snake($methodParameter->getName(), ' '),
                        ...$typeInfos,
                        'nullable' => $methodParameter->allowsNull(),
                    ];
                }

                if ($usable) {
                    $scopes[] = [
                        'id' => $scopeName,
                        'parameters' => $parameters,
                    ];
                }
            }
        }

        array_push($scopes, ...$lockedExistingScopes->values());

        return $scopes;
    }

    /**
     * @return ReflectionMethod[]
     */
    private function getScopeMethods(Model $model): array
    {
        $scopeMethods = [];

        foreach ((new ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($this->isDeprecatedMethod($method)) {
                continue;
            }
            $methodName = $method->getName();
            $isScope = $model->hasNamedScope($methodName)
                || (strpos($methodName, 'scope') === 0 && strlen($methodName) > strlen('scope'));

            if ($isScope) {
                $scopeMethods[] = $method;
            }
        }

        return $scopeMethods;
    }

    /**
     * @param  list<array<string, mixed>>  $properties
     * @param  list<string>  $existingRequestProps
     * @param  list<string>  $lockedRequestProps
     * @return list<string>
     */
    private function getRequestProperties(
        Model $model,
        string $option,
        array $properties,
        array $existingRequestProps,
        array $lockedRequestProps,
        string $attr
    ): array {
        $properties = collect($properties)->keyBy('id');
        $lockedExistingRequestProps = collect($existingRequestProps)
            ->keyBy(fn ($prop) => $prop)
            ->filter(fn ($prop) => in_array($prop, $lockedRequestProps));

        $requestProps = match ($option) {
            'none' => [],
            'model' => $this->getModelRequestOption($model, $attr),
            'all' => $properties
                ->pluck('id')
                ->values()
                ->all(),
            'attributes' => $properties
                ->where('type', '!=', 'relationship')
                ->pluck('id')
                ->values()
                ->all(),
            default => throw new InvalidArgumentException("invalid option '$option'"), // @codeCoverageIgnore
        };

        $finalRequestProps = [];
        foreach ($requestProps as $requestProp) {
            if (in_array($requestProp, $lockedRequestProps)) {
                if ($lockedExistingRequestProps->has($requestProp)) {
                    $finalRequestProps[] = $lockedExistingRequestProps->pull($requestProp);
                }
            } elseif ($properties->has($requestProp)) {
                $finalRequestProps[] = $requestProp;
            }
        }

        // we add remaining existing locked properties only if they exist in properties
        foreach ($lockedExistingRequestProps as $requestProp) {
            if ($properties->has($requestProp)) {
                $finalRequestProps[] = $requestProp;
            }
        }

        return $finalRequestProps;
    }

    /**
     * @return array<mixed>
     */
    private function getModelRequestOption(Model $model, string $attr): array
    {
        $value = $model->{$attr};

        return is_array($value)
            ? $value
            : throw new LogicException("invalid {$attr} in model ".get_class($model));
    }

    /**
     * @param  list<array<string, mixed>|string>  $scopes
     * @param  list<string>  $existingRequestScopes
     * @param  list<string>  $lockedRequestScopes
     * @return list<string>
     */
    private function getRequestScopes(
        Model $model,
        string $option,
        array $scopes,
        array $existingRequestScopes,
        array $lockedRequestScopes,
    ): array {
        $scopes = collect($scopes)->keyBy('id');
        $lockedExistingRequestScopes = collect($existingRequestScopes)
            ->keyBy(fn ($prop) => $prop)
            ->filter(fn ($prop) => in_array($prop, $lockedRequestScopes));

        $requestScopes = match ($option) {
            'none' => [],
            'model' => $this->getModelRequestOption($model, 'scopable'),
            'all' => $scopes
                ->pluck('id')
                ->values()
                ->all(),
            default => throw new InvalidArgumentException("invalid option '$option'"), // @codeCoverageIgnore
        };

        $finalRequestScopes = [];
        foreach ($requestScopes as $requestScope) {
            if (in_array($requestScope, $lockedRequestScopes)) {
                if ($lockedExistingRequestScopes->has($requestScope)) {
                    $finalRequestScopes[] = $lockedExistingRequestScopes->pull($requestScope);
                }
            } elseif ($scopes->has($requestScope)) {
                $finalRequestScopes[] = $requestScope;
            }
        }

        // we add remaining existing locked scopes only if they exist in scopes
        foreach ($lockedExistingRequestScopes as $requestScope) {
            if ($scopes->has($requestScope)) {
                $finalRequestScopes[] = $requestScope;
            }
        }

        return $finalRequestScopes;
    }

    /**
     * @param  array<string, mixed>  $entitySchema
     * @param  array<string, mixed>  $requestSchema
     */
    private function saveFile(Model $model, array $entitySchema, array $requestSchema): void
    {
        if ($this->getModelUniqueName($model) !== $entitySchema['id']) {
            throw new RuntimeException("mismatching 'id' and model unique name on entity schema");
        }
        if ($this->getModelUniqueName($model) !== $requestSchema['id']) {
            throw new RuntimeException("mismatching 'id' and model unique name on request schema");
        }

        $contents = [
            $this->getEntitySchemaPath($model) => $entitySchema,
            $this->getRequestSchemaPath($model) => $requestSchema,
        ];
        foreach ($this->enumSchemas as $class => $enumSchema) {
            $contents[$this->getEnumSchemaPath($class)] = $enumSchema;
        }

        foreach ($contents as $path => $content) {
            $dir = dirname($path);
            if (! file_exists($dir)) {
                mkdir($dir, recursive: true);
            }
            file_put_contents(
                $path,
                json_encode($content, $this->option('pretty') ? JSON_PRETTY_PRINT : 0)
            );
        }
    }

    private function getModelUniqueName(Model $model): string
    {
        return $this->getUniqueName(get_class($model));
    }

    private function getUniqueName(string $class): string
    {
        return $this->modelResolver->getUniqueName($class)
            ?? throw new LogicException('unique name is not defined for '.$class);
    }

    private function getModelReadableName(Model $model): string
    {
        return Str::snake($this->getModelUniqueName($model), ' ');
    }

    private function getEntitySchemaPath(Model $model): string
    {
        return $this->getEntitySchemaPathWithoutExtension($model).'.json';
    }

    private function getEntitySchemaLockPath(Model $model): string
    {
        return $this->getEntitySchemaPathWithoutExtension($model).'.lock';
    }

    private function getEntitySchemaPathWithoutExtension(Model $model): string
    {
        return EntityRequester::getEntitySchemaDirectory()
            .DIRECTORY_SEPARATOR.$this->getModelUniqueName($model);
    }

    private function getRequestSchemaPath(Model $model): string
    {
        return $this->getRequestSchemaPathWithoutExtension($model).'.json';
    }

    private function getRequestSchemaLockPath(Model $model): string
    {
        return $this->getRequestSchemaPathWithoutExtension($model).'.lock';
    }

    private function getRequestSchemaPathWithoutExtension(Model $model): string
    {
        return EntityRequester::getRequestSchemaDirectory()
            .DIRECTORY_SEPARATOR.$this->getModelUniqueName($model);
    }

    private function getEnumSchemaPath(string $class): string
    {
        return EntityRequester::getEnumSchemaDirectory()
            .DIRECTORY_SEPARATOR.$this->getUniqueName($class).'.json';
    }

    /**
     * @param  list<string>  $allowedValues
     */
    private function getRequestOption(string $option, array $allowedValues): string
    {
        $value = $this->option($option);

        while (! in_array($value, $allowedValues, true)) {
            if ($value) {
                $this->warn("Invalid option for --$option. Allowed values are: ".implode(', ', $allowedValues));
            }

            $value = $this->choice(
                $option == 'scopable'
                    ? 'Which scope should be filtrable ?'
                    : "Which properties should be $option ?",
                $allowedValues,
            );
        }

        return $value;
    }

    private function isDeprecatedMethod(ReflectionMethod $method): bool
    {
        foreach ($method->getAttributes() as $attribute) {
            if ($attribute->getName() == 'Deprecated') {
                return true;
            }
        }

        return false;
    }
}
