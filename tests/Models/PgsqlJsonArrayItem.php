<?php

namespace Tests\Models;

class PgsqlJsonArrayItem extends JsonArrayItem
{
    protected $connection = 'pgsql';
}
