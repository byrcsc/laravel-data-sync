<?php

declare(strict_types=1);

use ByRcsc\LaravelDataSync\Contracts\Reader;
use ByRcsc\LaravelDataSync\Definitions\Format;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

it('reports the configured path when a JSON row array cannot be found', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, '{"payload":{"items":[]}}');
    rewind($stream);

    expect(fn (): array => iterator_to_array(
        Format::json()->path('payload.products')->rows($stream),
    ))->toThrow(RuntimeException::class, 'JSON row path [payload.products] does not exist');

    fclose($stream);
});

it('reports the source line for malformed NDJSON', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, "{\"SKU\":\"A-1\"}\nnot-json\n");
    rewind($stream);

    expect(fn (): array => iterator_to_array(Format::ndjson()->rows($stream)))
        ->toThrow(RuntimeException::class, 'NDJSON line [2]');

    fclose($stream);
});

it('yields NDJSON without reading the complete stream', function (): void {
    $stream = fopen('php://memory', 'w+b');

    for ($index = 1; $index <= 5000; $index++) {
        fwrite($stream, json_encode(['SKU' => "SKU-{$index}"], JSON_THROW_ON_ERROR)."\n");
    }

    $length = ftell($stream);
    rewind($stream);
    $rows = Format::ndjson()->rows($stream);
    $rows->rewind();

    expect($rows->current())->toBe(['SKU' => 'SKU-1'])
        ->and(ftell($stream))->toBeLessThan($length);

    fclose($stream);
});

it('rejects invalid fixed-width ranges', function (): void {
    expect(fn () => Format::fixedWidth()->column('SKU', start: -1, length: 10))
        ->toThrow(InvalidArgumentException::class, 'start must be zero or greater')
        ->and(fn () => Format::fixedWidth()->column('SKU', start: 0, length: 0))
        ->toThrow(InvalidArgumentException::class, 'length must be greater than zero');
});

it('discovers JSON columns introduced after the first row', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, '[{"SKU":"A-1"},{"SKU":"A-2","EXTRA":"later"}]');
    rewind($stream);

    expect(Format::json()->header($stream))->toBe(['SKU', 'EXTRA']);

    fclose($stream);
});

it('discovers NDJSON columns introduced after the first row without buffering rows', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, "{\"SKU\":\"A-1\"}\n{\"SKU\":\"A-2\",\"EXTRA\":\"later\"}\n");
    rewind($stream);

    expect(Format::ndjson()->header($stream))->toBe(['SKU', 'EXTRA']);

    fclose($stream);
});

it('rejects truncated fixed-width records with the source line', function (): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, "short\n");
    rewind($stream);
    $reader = Format::fixedWidth()->column('SKU', start: 0, length: 8);

    expect(fn (): array => iterator_to_array($reader->rows($stream)))
        ->toThrow(RuntimeException::class, 'Fixed-width line [1] is 5 bytes');

    fclose($stream);
});

it('keeps every digit of a JSON number', function (string $number, string $read): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, "[{\"PRICE\":{$number}}]");
    rewind($stream);
    $json = iterator_to_array(Format::json()->rows($stream), false);
    ftruncate($stream, 0);
    rewind($stream);
    fwrite($stream, "{\"PRICE\":{$number}}\n");
    rewind($stream);

    expect($json)->toBe([['PRICE' => $read]])
        ->and(iterator_to_array(Format::ndjson()->rows($stream), false))->toBe([['PRICE' => $read]]);

    fclose($stream);
})->with([
    'more than 14 digits' => ['1234567890123.45', '1234567890123.45'],
    'more than 64 bits' => ['12345678901234567890', '12345678901234567890'],
    'a whole float' => ['5.0', '5'],
]);

it('reads a spreadsheet number with the 15 digits Excel shows', function (string $stored, string $read): void {
    $path = tempnam(sys_get_temp_dir(), 'xlsx');
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['PRICE']));
    $writer->addRow(Row::fromValues([1.5]));
    $writer->close();
    // The writer rounds, so the stored digits are put into the sheet directly.
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<v>1.5</v>', "<v>{$stored}</v>", $sheet));
    $zip->close();
    $stream = fopen($path, 'rb');

    expect(iterator_to_array(Format::xlsx()->rows($stream), false))->toBe([['PRICE' => $read]]);

    fclose($stream);
    unlink($path);
})->with([
    'binary noise' => ['14.600000000000001', '14.6'],
    '15 digits' => ['1234567890123.45', '1234567890123.45'],
]);

it('skips blank lines without losing the row numbers', function (Reader $format, string $contents): void {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $contents);
    rewind($stream);

    expect(array_keys(iterator_to_array($format->rows($stream))))->toBe([2, 4]);

    fclose($stream);
})->with([
    'csv' => fn (): array => [Format::csv(), "SKU,NAME\nA-1,Alpha\n\nB-2,Beta\n\n"],
    'fixed width' => fn (): array => [Format::fixedWidth()->column('SKU', 0, 3), "\nA-1\n\nB-2\n\n"],
]);
