<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

class JsonArrayItem extends Model
{
    public $timestamps = false;

    protected $table = 'json_array_items';

    protected $guarded = [];

    protected $casts = [
        'tags' => 'array',
        'data' => 'array',
    ];
}
