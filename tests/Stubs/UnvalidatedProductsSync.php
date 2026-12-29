<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Tests\Stubs;

use ByRcsc\LaravelDataSync\Definitions\Field;
use ByRcsc\LaravelDataSync\Definitions\Source;
use ByRcsc\LaravelDataSync\Enums\WriteMode;
use Illuminate\Database\Eloquent\Model;

/**
 * No rules, so a bad value reaches the database.
 */
final class UnvalidatedProductsSync extends ProductSyncDefinition
{
    /** @var class-string<Model> */
    public static string $model = Product::class;

    public static WriteMode $writeMode = WriteMode::Upsert;

    public function name(): string
    {
        return 'unvalidated-products';
    }

    public function source(): Source
    {
        return Source::disk('incoming')->path('unvalidated.csv');
    }

    public function model(): string
    {
        return self::$model;
    }

    public function fields(): array
    {
        return [
            Field::make('sku', from: 'SKU'),
            Field::make('name', from: 'NAME'),
        ];
    }

    public function rules(): array
    {
        return [];
    }

    public function writeMode(): WriteMode
    {
        return self::$writeMode;
    }
}
