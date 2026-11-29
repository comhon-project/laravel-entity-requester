<?php

namespace Comhon\EntityRequester\Facades;

use Comhon\EntityRequester\DTOs\EntityRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Builder<Model> fromInputs(array<string, mixed> $inputs, ?string $modelClass = null)
 * @method static Builder<Model> fromEntityRequest(EntityRequest $entityRequest)
 *
 * @see \Comhon\EntityRequester\Factories\EloquentBuilderFactory
 */
class EloquentBuilderFactory extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Comhon\EntityRequester\Factories\EloquentBuilderFactory::class;
    }
}
