<?php

namespace Tests\Models;

use App\Models\Post;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrossDatabasePost extends Post
{
    protected $table = 'posts';

    public function owner(): BelongsTo
    {
        return $this->belongsTo(SecondaryDatabaseUser::class, 'owner_id');
    }
}
