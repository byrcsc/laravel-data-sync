<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A model with a default value, soft deletes, and a match column that is not
 * fillable.
 */
final class CatalogueProduct extends Model
{
    use SoftDeletes;

    /** @var list<string> */
    protected $fillable = ['name'];

    /** @var array<string, mixed> */
    protected $attributes = ['category' => 'draft'];

    public $timestamps = false;

    protected $table = 'products';
}
