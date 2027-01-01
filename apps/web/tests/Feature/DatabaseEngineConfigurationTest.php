<?php

namespace Tests\Feature;

use Tests\TestCase;

class DatabaseEngineConfigurationTest extends TestCase
{
    public function test_mysql_family_connections_default_to_innodb_without_changing_sqlite(): void
    {
        foreach (['mysql'] as $name) {
            $connection = config('database.connections.'.$name);
            $this->assertSame('InnoDB', $connection['engine']);

            if (extension_loaded('pdo_mysql')) {
                $attribute = PHP_VERSION_ID >= 80500
                    ? \Pdo\Mysql::ATTR_INIT_COMMAND
                    : \PDO::MYSQL_ATTR_INIT_COMMAND;
                $this->assertSame('SET SESSION default_storage_engine = InnoDB', $connection['options'][$attribute]);
            } else {
                $this->assertSame([], $connection['options']);
            }
        }

        $sqlite = config('database.connections.sqlite');
        $this->assertSame('sqlite', $sqlite['driver']);
        $this->assertArrayNotHasKey('engine', $sqlite);
    }
}
