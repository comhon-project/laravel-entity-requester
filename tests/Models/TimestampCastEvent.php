<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

class TimestampCastEvent extends Model
{
    protected $connection = 'secondary';

    protected $table = 'events';

    protected $casts = [
        'published_at' => 'timestamp',
    ];
}
