<?php

declare(strict_types=1);

use ByRcsc\LaravelDataSync\Support\ErrorText;
use Illuminate\Database\QueryException;

it('drops the values a driver message quotes', function (string $message, string $stored): void {
    $exception = new QueryException('testing', 'insert into "people" values (?)', ['Jane Doe'], new PDOException($message));

    expect(ErrorText::for($exception))->toBe($stored);
})->with([
    'mysql duplicate key' => [
        "SQLSTATE[23000]: 1062 Duplicate entry 'Jane Doe' for key 'people.name'",
        "SQLSTATE[23000]: 1062 Duplicate entry [hidden] for key 'people.name'",
    ],
    'mysql wrong value' => [
        "SQLSTATE[HY000]: 1366 Incorrect integer value: 'Jane Doe' for column 'age' at row 1",
        "SQLSTATE[HY000]: 1366 Incorrect integer value: [hidden] for column 'age' at row 1",
    ],
    'mysql long value' => [
        "SQLSTATE[22001]: 1406 Data too long for column 'name' at row 1",
        "SQLSTATE[22001]: 1406 Data too long for column 'name' at row 1",
    ],
    'postgres duplicate key' => [
        "SQLSTATE[23505]: duplicate key value violates unique constraint \"people_name\"\nDETAIL:  Key (name)=(Jane Doe) already exists.",
        'SQLSTATE[23505]: duplicate key value violates unique constraint "people_name"',
    ],
    'postgres wrong value' => [
        "SQLSTATE[22P02]: invalid input syntax for type integer: \"Jane Doe\"\nCONTEXT:  unnamed portal parameter $1 = 'Jane Doe'",
        'SQLSTATE[22P02]: invalid input syntax for type integer: [hidden]',
    ],
    'postgres SQL excerpt' => [
        "SQLSTATE[42P01]: relation \"people\" does not exist\nLINE 1: select * from \"people\" where \"name\" = 'Jane Doe'\n                      ^",
        'SQLSTATE[42P01]: relation "people" does not exist',
    ],
    'postgres out of range' => [
        'SQLSTATE[22003]: value "99999999999" is out of range for type integer',
        'SQLSTATE[22003]: value [hidden] is out of range for type integer',
    ],
    'sql server duplicate key' => [
        "SQLSTATE[23000]: Cannot insert duplicate key in object 'dbo.people'. The duplicate key value is (Jane Doe).",
        "SQLSTATE[23000]: Cannot insert duplicate key in object 'dbo.people'. The duplicate key value is [hidden].",
    ],
]);

it('cuts a message to fit its column without splitting a character', function (): void {
    $stored = ErrorText::for(new RuntimeException(str_repeat('é', 40_000)));

    expect(strlen($stored))->toBe(ErrorText::MAX_BYTES)
        ->and(mb_check_encoding($stored, 'UTF-8'))->toBeTrue();
});
