<?php

namespace Tests\Models;

use App\Models\User;

class PgsqlUser extends User
{
    protected $connection = 'pgsql';
}
