<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

class Needle extends Model
{
    public $timestamps = false;

    protected $table = 'needle';

    protected $guarded = [];

    protected $casts = [
        'value' => 'array',
    ];
}
