<?php

namespace Comhon\EntityRequester\Database;

class AliasCounter
{
    private static int $current = 0;

    public static function increment(): int
    {
        return ++self::$current;
    }

    public static function reset(): int
    {
        return self::$current = 0;
    }
}
