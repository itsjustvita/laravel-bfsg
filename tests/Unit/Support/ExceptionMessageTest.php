<?php

namespace ItsJustVita\LaravelBfsg\Tests\Unit\Support;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Database\UniqueConstraintViolationException;
use ItsJustVita\LaravelBfsg\Support\ExceptionMessage;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class ExceptionMessageTest extends TestCase
{
    private static function driver(): PDOException
    {
        $exception = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'max@shop.test' for key 'users_email_unique'");
        $exception->errorInfo = ['23000', 1062, "Duplicate entry 'max@shop.test' for key 'users_email_unique'"];

        return $exception;
    }

    /** @param class-string<QueryException> $class */
    private static function query(?Throwable $previous = null, string $class = QueryException::class): QueryException
    {
        return new $class('mysql', 'insert into `users` (`email`) values (?)', ['max@shop.test'], $previous ?? self::driver());
    }

    #[DataProvider('databaseErrors')]
    public function test_a_database_error_shows_its_codes_only(Throwable $exception, string $expected): void
    {
        $this->assertSame($expected, ExceptionMessage::of($exception));
    }

    /** @return array<string, array{0: Throwable, 1: string}> */
    public static function databaseErrors(): array
    {
        $query = self::query();
        $coded = new PDOException("SQLSTATE[42S22]: Column not found: 1054 Unknown column 's3cret' in 'where clause'");
        $strange = new PDOException('s3cret');
        $strange->errorInfo = ['s3cret', 's3cret', 's3cret'];
        $deep = $query;

        for ($i = 0; $i < 40; $i++) {
            $deep = new RuntimeException('s3cret', 0, $deep);
        }

        return [
            'a query exception' => [$query, 'SQLSTATE[23000], driver code 1062'],
            'a unique constraint' => [self::query(class: UniqueConstraintViolationException::class), 'SQLSTATE[23000], driver code 1062'],
            'PDO on its own' => [self::driver(), 'SQLSTATE[23000], driver code 1062'],
            'PDO without error information' => [$coded, 'SQLSTATE[42S22]'],
            'PDO without any code' => [$strange, 'database error'],
            'a database that does not exist' => [self::query(new SQLiteDatabaseDoesNotExistException('/srv/shop/s3cret.sqlite')), 'caused by '.SQLiteDatabaseDoesNotExistException::class],
            'a deadlock' => [new DeadlockException($query->getMessage(), 0, $query), 'SQLSTATE[23000], driver code 1062'],
            'a lost connection around a query' => [new LostConnectionException($query->getMessage(), 0, $query), 'caused by '.QueryException::class.', SQLSTATE[23000], driver code 1062'],
            'the message handed on' => [new RuntimeException('Import failed: '.$query->getMessage(), 0, $query), 'caused by '.QueryException::class.', SQLSTATE[23000], driver code 1062'],
            // A value, a part or another spelling of the text below cannot be told from a harmless word
            'a message with a bound value' => [new RuntimeException('No account for MAX@shop.test', 0, $query), 'caused by '.QueryException::class.', SQLSTATE[23000], driver code 1062'],
            'a query further down' => [new RuntimeException('max@shop.test', 0, new RuntimeException('max@shop.test', 0, $query)), 'caused by '.QueryException::class.', SQLSTATE[23000], driver code 1062'],
            'more exceptions than are followed' => [$deep, 'message not shown'],
            'the message without the query exception' => [new RuntimeException('Import failed: '.$query->getMessage()), 'SQLSTATE[23000]'],
            'the same without a SQLSTATE' => [new RuntimeException('could not find driver (Connection: mysql, SQL: select s3cret)'), 'database error'],
        ];
    }

    public function test_any_other_exception_keeps_its_message(): void
    {
        $this->assertSame('No widget', ExceptionMessage::of(new RuntimeException('No widget', 0, new RuntimeException('below'))));
        $this->assertSame('Lost connection and no reconnector available.', ExceptionMessage::of(new LostConnectionException('Lost connection and no reconnector available.')));
        $this->assertSame('', ExceptionMessage::of(new RuntimeException));
    }
}
