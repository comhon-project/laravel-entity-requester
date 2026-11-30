<?php

namespace Tests\Models;

use App\Models\User;

class SqliteUser extends User
{
    protected $connection = 'sqlite';
}
