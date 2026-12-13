<?php

namespace Tests;

use App\Providers\WorkbenchServiceProvider;
use Comhon\EntityRequester\EntityRequesterServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function getPackageProviders($app)
    {
        return [
            EntityRequesterServiceProvider::class,
            WorkbenchServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        // ODBC Driver 18 encrypts by default, local and CI servers use a self-signed certificate
        $app['config']->set('database.connections.sqlsrv.trust_server_certificate', true);

        if (! Schema::hasTable('users')) {
            foreach (File::allFiles(__DIR__.'/../workbench/database/Migrations') as $migration) {
                (include $migration->getRealPath())->up();
            }
        }
    }

    public static function providerBoolean()
    {
        return [
            [true],
            [false],
        ];
    }

    /**
     * SQL Server condition of a json contains comparing an array item with a needle.
     */
    protected function getSqlServerSameJsonValue(string $item, string $needle): string
    {
        $decimal = fn (string $alias) => "try_cast($alias.[value] as decimal(38, 18))";
        $float = fn (string $alias) => "try_cast($alias.[value] as float)";
        $sameNumber = "(({$decimal($item)} = {$decimal($needle)} or {$decimal($item)} is null or {$decimal($needle)} is null)"
            ." and {$float($item)} = {$float($needle)})";
        $sameText = "cast($item.[value] as varbinary(max)) = cast($needle.[value] as varbinary(max))"
            ." and datalength($item.[value]) = datalength($needle.[value])";

        return "$item.[type] = $needle.[type] and ($item.[type] = 0"
            ." or ($item.[type] = 2 and $sameNumber) or ($item.[type] in (1, 3) and $sameText))";
    }

    protected function getRawSqlAccordingDriver(string $rawSql): string
    {
        $connectionName = config('database.default');
        $driver = config("database.connections.{$connectionName}.driver");

        if ($driver == 'sqlsrv') {
            $rawSql = preg_replace('/"([^"]*)"/', '[$1]', $rawSql);
        } elseif ($driver != 'pgsql' && $driver != 'sqlite') {
            $rawSql = str_replace('"', '`', $rawSql);
        }
        if ($driver == 'pgsql') {
            $rawSql = str_replace(
                ['" like ', '" not like ', '" ilike ', '" not ilike '],
                ['"::text like ', '"::text not like ', '"::text ilike ', '"::text not ilike '],
                $rawSql
            );
        }

        return $rawSql;
    }
}
