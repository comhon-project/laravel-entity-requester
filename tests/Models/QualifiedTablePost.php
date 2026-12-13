<?php

namespace Tests\Models;

use App\Models\Post;

class QualifiedTablePost extends Post
{
    public function getTable()
    {
        $connection = config('database.default');
        $schema = match (config("database.connections.$connection.driver")) {
            'sqlite' => 'main',
            'pgsql' => 'public',
            'sqlsrv' => 'dbo',
            default => config("database.connections.$connection.database"),
        };

        return "$schema.posts";
    }
}
