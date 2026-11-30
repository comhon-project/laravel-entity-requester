<?php

namespace Comhon\EntityRequester\Factories\Schema;

use Comhon\EntityRequester\Exceptions\SchemaNotFoundException;
use Comhon\EntityRequester\Facades\EntityRequester;
use Comhon\EntityRequester\Interfaces\CacheableInterface;
use Comhon\EntityRequester\Interfaces\ResponsableInterface;
use Comhon\ModelResolverContract\ModelResolverInterface;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * @template TSchema of object
 */
abstract class AbstractJsonFileFactory implements CacheableInterface, ResponsableInterface
{
    /**
     * @var array<string, TSchema>
     */
    protected array $collection = [];

    private Repository $cache;

    abstract protected function getName(): string;

    /**
     * @param  array<string, mixed>  $data  decoded json schema
     * @return TSchema
     */
    abstract protected function instantiate(array $data): object;

    abstract protected function getDirectory(): string;

    /**
     * @return TSchema
     */
    public function get(string $id): object
    {
        $id = $this->resolveId($id);

        if (! isset($this->collection[$id])) {
            $this->register($id);
        }

        return $this->collection[$id];
    }

    public function getJson(string $id): string
    {
        $id = $this->resolveId($id);

        $loader = function () use ($id) {
            try {
                $content = file_get_contents($this->getPath($id));
            } catch (\Throwable $th) {
                throw new SchemaNotFoundException($this->getName(), $id);
            }

            return $content !== false
                ? $content
                : throw new SchemaNotFoundException($this->getName(), $id);
        };

        return EntityRequester::useCache()
            ? $this->getCache()->rememberForever("entity-requester::{$this->getName()}-json::{$id}", $loader)
            : $loader();
    }

    /**
     * @see Comhon\EntityRequester\Interfaces\ResponsableInterface::response()
     */
    public function response(string $id, $request): JsonResponse
    {
        return new JsonResponse($this->getJson($id), json: true);
    }

    /**
     * @see Comhon\EntityRequester\Interfaces\CacheableInterface::refresh()
     */
    public function refresh(?string $id = null): void
    {
        if ($id !== null) {
            $id = $this->resolveId($id);
            $this->getCache()->forget("entity-requester::{$this->getName()}-object::{$id}");
            $this->getCache()->forget("entity-requester::{$this->getName()}-json::{$id}");
            unset($this->collection[$id]);
        } elseif (($cache = $this->getCache()) instanceof TaggedCache) {
            $cache->flush();
            $this->collection = [];
        } else {
            throw new LogicException('cannot flush cache, cache driver must manage tags');
        }
    }

    public function getCache(): Repository
    {
        if (! isset($this->cache)) {
            $this->cache = Cache::getStore() instanceof TaggableStore
                ? Cache::tags(["entity-requester::{$this->getName()}"])
                : Cache::store();
        }

        return $this->cache;
    }

    public function getPath(string $id): string
    {
        return $this->getDirectory().DIRECTORY_SEPARATOR.$id.'.json';
    }

    protected function register(string $id): void
    {
        $loader = function () use ($id) {
            $data = json_decode($this->getJson($id), true);

            return $this->instantiate($data);
        };
        $this->collection[$id] = EntityRequester::useCache()
            ? $this->getCache()->rememberForever("entity-requester::{$this->getName()}-object::{$id}", $loader)
            : $loader();
    }

    private function resolveId(string $id): string
    {
        if (! str_contains($id, '\\')) {
            return $id;
        }

        return app(ModelResolverInterface::class)->getUniqueName($id)
            ?? throw new LogicException("model $id doesn't have unique name");
    }
}
