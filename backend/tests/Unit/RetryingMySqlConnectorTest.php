<?php

namespace Tests\Unit;

use App\Database\RetryingMySqlConnector;
use PDO;
use PDOException;
use Tests\TestCase;

/** The shared MySQL server can be full for a moment: connect waits and tries again (30 Dec 2026). */
class RetryingMySqlConnectorTest extends TestCase
{
    private function connector(array $failures): RetryingMySqlConnector
    {
        return new class($failures) extends RetryingMySqlConnector
        {
            public array $waits = [];

            public int $calls = 0;

            public function __construct(private array $failures) {}

            protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
            {
                $this->calls++;
                if ($this->failures) {
                    throw array_shift($this->failures);
                }

                return new PDO('sqlite::memory:');
            }

            protected function pause(int $milliseconds): void
            {
                $this->waits[] = $milliseconds;
            }
        };
    }

    private static function full(): PDOException
    {
        $e = new PDOException('SQLSTATE[HY000] [1040] Too many connections');
        $e->errorInfo = ['HY000', 1040, 'Too many connections'];

        return $e;
    }

    public function test_a_full_server_is_tried_again_with_growing_waits(): void
    {
        $c = $this->connector([self::full(), self::full()]);
        $pdo = $c->createConnection('mysql:host=x', ['username' => 'u', 'password' => 'p', 'connect_retries' => 4], []);

        $this->assertInstanceOf(PDO::class, $pdo);
        $this->assertSame(3, $c->calls);
        $this->assertSame([250, 500], $c->waits);
    }

    public function test_it_gives_up_after_the_set_number_of_tries(): void
    {
        $c = $this->connector([self::full(), self::full(), self::full()]);
        try {
            $c->createConnection('mysql:host=x', ['username' => 'u', 'password' => 'p', 'connect_retries' => 2], []);
            $this->fail('expected the error after 3 tries');
        } catch (PDOException $e) {
            $this->assertStringContainsString('[1040]', $e->getMessage());
        }
        $this->assertSame(3, $c->calls);
    }

    public function test_other_errors_are_not_retried(): void
    {
        $denied = fn () => new PDOException('SQLSTATE[HY000] [1045] Access denied for user');
        $c = $this->connector([$denied(), $denied(), $denied()]);
        $this->expectException(PDOException::class);
        try {
            $c->createConnection('mysql:host=x', ['username' => 'u', 'password' => 'p'], []);
        } finally {
            $this->assertSame([], $c->waits, 'no extra tries for errors other than a full server');
        }
    }

    public function test_it_is_the_connector_laravel_uses_for_mysql(): void
    {
        $this->assertInstanceOf(RetryingMySqlConnector::class, $this->app->make('db.connector.mysql'));
    }
}
