<?php

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;

class SecondaryConnectionUser extends Model
{
    protected $connection = 'secondary';

    protected $table = 'users';
}
