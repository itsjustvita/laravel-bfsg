<?php

namespace ItsJustVita\LaravelBfsg\Support;

use ItsJustVita\LaravelBfsg\Http\FetchFailed;
use PDOException;
use Throwable;

/**
 * The message of an exception as the console, a report or an MCP answer may show it.
 *
 * The rule: no text of an exception is shown when a database error (a PDOException, so every QueryException) is in its
 * chain of previous exceptions, itself included. Laravel's message of a failed query holds the SQL with its bindings, and
 * the driver's own text can hold a bound value (`Duplicate entry 'max@…'`). An exception around it often repeats such
 * text, whole, cut or reworded, which no comparison finds reliably: so its message is left out even when it is harmless.
 * What remains are the SQLSTATE and the driver's error code, for an outer exception behind the class of the database error:
 *
 *     SQLSTATE[23000], driver code 1062
 *     caused by Illuminate\Database\QueryException, SQLSTATE[23000], driver code 1062
 *
 * A message that quotes a database error without having it in its chain is left out as well. Any other message is returned
 * as it is: credentials in URLs and control characters are the caller's work (Sanitizer).
 *
 * @internal
 */
final class ExceptionMessage
{
    /** At most this many exceptions of a chain are looked at; the message above a longer one is not shown. */
    private const MAX_CHAIN = 32;

    public static function of(Throwable $exception): string
    {
        $chain = [];
        $error = null;

        for ($next = $exception; $next !== null && count($chain) < self::MAX_CHAIN; $next = $next->getPrevious()) {
            $chain[] = $next;
            $error ??= $next instanceof PDOException ? $next : null;
        }

        if ($error === null && $next !== null) {
            return 'message not shown';
        }

        if ($error === null && ! self::quotesDatabaseError($exception)) {
            return $exception->getMessage();
        }

        $parts = $error === null || $error === $exception ? [] : ['caused by '.get_debug_type($error)];
        $codes = self::codes($chain);
        $last = $chain[count($chain) - 1];

        if ($codes === [] && $error !== null && $last !== $error) {
            // No connection was made: the class says why (SQLiteDatabaseDoesNotExistException)
            $parts[] = 'caused by '.get_debug_type($last);
        }

        return implode(', ', [...$parts, ...$codes]) ?: 'database error';
    }

    /** Whether the message repeats that of a database error. A FetchFailed names a cause this class has worded already. */
    private static function quotesDatabaseError(Throwable $exception): bool
    {
        $message = $exception->getMessage();

        return ! $exception instanceof FetchFailed
            && (str_contains($message, 'SQLSTATE[') || (str_contains($message, '(Connection: ') && str_contains($message, 'SQL: ')));
    }

    /**
     * The SQLSTATE and the driver's code from the errorInfo of the first exception that has it, else the SQLSTATE PDO writes
     * into the message. Only what has the form of a code is used: errorInfo can be set to anything.
     *
     * @param  list<Throwable>  $chain
     * @return list<string>
     */
    private static function codes(array $chain): array
    {
        foreach ($chain as $exception) {
            $info = $exception instanceof PDOException ? (array) $exception->errorInfo : [];

            if (is_string($info[0] ?? null) && preg_match('/^[0-9A-Z]{5}$/D', $info[0]) === 1) {
                return ["SQLSTATE[{$info[0]}]", ...(is_int($info[1] ?? null) ? ["driver code {$info[1]}"] : [])];
            }
        }

        foreach ($chain as $exception) {
            if (preg_match('/SQLSTATE\[[0-9A-Z]{5}\]/', $exception->getMessage(), $state) === 1) {
                return [$state[0]];
            }
        }

        return [];
    }
}
