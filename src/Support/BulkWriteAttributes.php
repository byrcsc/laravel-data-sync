<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Support;

use Illuminate\Database\Eloquent\Model;

final class BulkWriteAttributes
{
    /**
     * The column values an insert or upsert writes for one row. Filling a model
     * applies its casts and mutators, and the timestamps are set by hand
     * because a query-builder write skips Eloquent's save().
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function for(string $modelClass, array $row): array
    {
        $model = new $modelClass;
        $model->forceFill($row);

        if ($model->usesTimestamps()) {
            $timestamp = $model->freshTimestampString();
            $createdAt = $model->getCreatedAtColumn();
            $updatedAt = $model->getUpdatedAtColumn();

            if ($createdAt !== null && $createdAt !== '') {
                $model->setAttribute($createdAt, $timestamp);
            }

            if ($updatedAt !== null && $updatedAt !== '') {
                $model->setAttribute($updatedAt, $timestamp);
            }
        }

        return $model->getAttributes();
    }

    /**
     * The columns an upsert overwrites on a record that already exists. A model's
     * `$attributes` defaults are for new records, so a default column is left out
     * unless the sync maps it or a mutator set it.
     *
     * @param  class-string<Model>  $modelClass
     * @param  non-empty-list<array<string, mixed>>  $rows  the mapped rows
     * @param  non-empty-list<array<string, mixed>>  $written  what for() returned for them
     * @param  list<string>  $matchOn
     * @return list<string>
     */
    public static function updated(string $modelClass, array $rows, array $written, array $matchOn): array
    {
        $model = new $modelClass;
        $kept = [...$matchOn, $model->getCreatedAtColumn()];
        $mapped = array_replace(...$rows);

        foreach ($model->getAttributes() as $column => $default) {
            $values = array_unique(array_column($written, $column), SORT_REGULAR);

            if (! array_key_exists($column, $mapped) && $values === [$default]) {
                $kept[] = $column;
            }
        }

        return array_values(array_diff(array_keys($written[0]), $kept));
    }
}
