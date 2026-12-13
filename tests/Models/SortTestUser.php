<?php

namespace Tests\Models;

use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SortTestUser extends User
{
    protected $table = 'users';

    public function lastPosts(): HasMany
    {
        return $this->hasMany(Post::class, 'owner_id')->orderByDesc('id')->limit(2);
    }

    public function orderedPosts(): HasMany
    {
        return $this->hasMany(Post::class, 'owner_id')->orderByRaw('case when posts.name = ? then 0 else 1 end', ['a']);
    }

    public function newestPost(): HasOne
    {
        return $this->hasOne(Post::class, 'owner_id')->latest('id');
    }

    public function preferredPost(): HasOne
    {
        return $this->hasOne(ScopedPost::class, 'owner_id')->orderByRaw('case when posts.name = ? then 0 else 1 end', ['a']);
    }

    public function slimPosts(): HasMany
    {
        return $this->hasMany(Post::class, 'owner_id')->select('id', 'owner_id');
    }

    public function qualifiedPosts(): HasMany
    {
        return $this->hasMany(QualifiedTablePost::class, 'owner_id');
    }
}
