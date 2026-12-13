<?php

namespace Tests\Models;

use App\Models\User;

class SecondaryDatabaseUser extends User
{
    protected $connection = 'secondary';

    protected $table = 'users';
}
