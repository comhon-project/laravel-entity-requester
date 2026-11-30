<?php

namespace Comhon\EntityRequester\Database;

class Utils
{
    public static function generateAlias(string $table): string
    {
        return 'alias_'.self::unqualify($table).'_'.(AliasCounter::increment());
    }

    /**
     * Remove the schema/database prefix of a table or column name.
     */
    public static function unqualify(string $name): string
    {
        return substr((string) strrchr('.'.$name, '.'), 1);
    }

    public static function qualify(string $column, ?string $table): string
    {
        if (! $table) {
            return $column;
        }

        return $table.'.'.self::unqualify($column);
    }
}
