<?php

namespace Tests\Models;

use App\Models\Post;
use Illuminate\Database\Eloquent\Builder;

class ScopedPost extends Post
{
    protected $table = 'posts';

    protected static function booted(): void
    {
        static::addGlobalScope('visible', fn (Builder $query) => $query->where('posts.name', '<>', 'hidden'));
    }
}
