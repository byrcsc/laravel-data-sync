<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Tests\Stubs;

use Closure;
use Illuminate\Database\Query\Builder;

final class DatabaseProductsSync extends DatabaseProductSyncDefinition
{
    /**
     * @param  (Closure(Builder): Builder)|null  $narrow
     */
    public function __construct(
        private readonly ?Closure $narrow = null,
    ) {}

    public function query(Builder $query): Builder
    {
        $query = parent::query($query);

        return $this->narrow instanceof Closure ? ($this->narrow)($query) : $query;
    }

    public function name(): string
    {
        return 'database-products';
    }
}
