<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Support;

use Illuminate\Database\QueryException;
use Throwable;

final class ErrorText
{
    /**
     * A MySQL `text` column holds 65,535 bytes, and strict mode rejects a longer
     * value, which would leave the run without its final status.
     */
    public const int MAX_BYTES = 60_000;

    /**
     * Driver messages that quote a value from the row or part of the SQL, and what
     * replaces them.
     */
    private const array QUOTED_VALUES = [
        "/Duplicate entry '.*' for key/s" => 'Duplicate entry [hidden] for key',
        "/(incorrect [\\w ]+ value): '.*'(?= for |$)/is" => '$1: [hidden]',
        '/The duplicate key value is \(.*\)/s' => 'The duplicate key value is [hidden]',
        "/(converting the \\w+ value) '.*' to/is" => '$1 [hidden] to',
        '/(invalid input (?:syntax|value) for [^:]+): ".*"/s' => '$1: [hidden]',
        '/(value) ".*" (is out of range)/s' => '$1 [hidden] $2',
        '/(field value out of range): ".*"/s' => '$1: [hidden]',
        '/\s*(?:LINE \d+|DETAIL|QUERY|CONTEXT):.*/s' => '',
    ];

    /**
     * The message to store for an exception. A query exception repeats the SQL
     * with every bound value, so only the driver's own message is kept, without
     * the values it quotes.
     */
    public static function for(Throwable $exception): string
    {
        if (! $exception instanceof QueryException) {
            return self::fit($exception->getMessage());
        }

        $message = $exception->getPrevious()?->getMessage() ?? "Database error [{$exception->getCode()}].";

        return self::fit((string) preg_replace(
            array_keys(self::QUOTED_VALUES),
            array_values(self::QUOTED_VALUES),
            mb_scrub($message, 'UTF-8'),
        ));
    }

    public static function fit(string $message): string
    {
        return mb_strcut(mb_scrub($message, 'UTF-8'), 0, self::MAX_BYTES, 'UTF-8');
    }
}
