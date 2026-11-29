<?php

namespace Comhon\EntityRequester;

use Comhon\EntityRequester\Interfaces\CacheableInterface;
use Comhon\EntityRequester\Interfaces\EntitySchemaFactoryInterface;
use Comhon\EntityRequester\Interfaces\EnumSchemaFactoryInterface;
use Comhon\EntityRequester\Interfaces\RequestSchemaFactoryInterface;
use LogicException;

class EntityRequester
{
    public function getEntitySchemaDirectory(): string
    {
        return config('entity-requester.entity_schema_directory')
            ?? base_path('schemas'.DIRECTORY_SEPARATOR).'entities';
    }

    public function getRequestSchemaDirectory(): string
    {
        return config('entity-requester.request_schema_directory')
        ?? base_path('schemas'.DIRECTORY_SEPARATOR).'requests';
    }

    public function getEnumSchemaDirectory(): string
    {
        return config('entity-requester.enum_schema_directory')
        ?? base_path('schemas'.DIRECTORY_SEPARATOR).'enums';
    }

    public function useCache(): bool
    {
        return config('entity-requester.use_cache') ?? false;
    }

    public function refreshCache(): void
    {
        $this->refreshEntityCache();
        $this->refreshRequestCache();
        $this->refreshEnumCache();
    }

    /**
     * @param  ?string  $schemaId  if string given, refresh only given entity schema.
     *                             otherwise, flush all entity schemas (usable only for TaggableStore).
     */
    public function refreshEntityCache(?string $schemaId = null): void
    {
        $factory = app(EntitySchemaFactoryInterface::class);
        // @phpstan-ignore instanceof.alwaysTrue (factory may be rebound in the container to a non cacheable implementation)
        $factory instanceof CacheableInterface
            ? $factory->refresh($schemaId)
            : throw new LogicException('Entity schema factory must be instance of CacheableInterface to refresh cache');
    }

    /**
     * @param  ?string  $schemaId  if string given, refresh only given request schema.
     *                             otherwise, flush all request schemas (usable only for TaggableStore).
     */
    public function refreshRequestCache(?string $schemaId = null): void
    {
        $factory = app(RequestSchemaFactoryInterface::class);
        // @phpstan-ignore instanceof.alwaysTrue (factory may be rebound in the container to a non cacheable implementation)
        $factory instanceof CacheableInterface
            ? $factory->refresh($schemaId)
            : throw new LogicException('Request schema factory must be instance of CacheableInterface to refresh cache');
    }

    /**
     * @param  ?string  $schemaId  if string given, refresh only given enum schema.
     *                             otherwise, flush all enum schemas (usable only for TaggableStore).
     */
    public function refreshEnumCache(?string $schemaId = null): void
    {
        $factory = app(EnumSchemaFactoryInterface::class);
        // @phpstan-ignore instanceof.alwaysTrue (factory may be rebound in the container to a non cacheable implementation)
        $factory instanceof CacheableInterface
            ? $factory->refresh($schemaId)
            : throw new LogicException('Enum schema factory must be instance of CacheableInterface to refresh cache');
    }
}
