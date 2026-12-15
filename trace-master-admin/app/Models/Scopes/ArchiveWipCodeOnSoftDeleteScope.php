<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\DB;

/**
 * Ensures mass soft-delete clears `wip_code` so UNIQUE(wip_code) applies only to active rows.
 */
class ArchiveWipCodeOnSoftDeleteScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        //
    }

    public function extend(Builder $builder): void
    {
        $builder->onDelete(function (Builder $builder) {
            /** @var \App\Models\WipLabel $model */
            $model = $builder->getModel();
            $column = $model->getDeletedAtColumn();
            $timestamp = $model->freshTimestampString();

            $updates = [
                'deleted_wip_code' => DB::raw('COALESCE(deleted_wip_code, wip_code)'),
                'wip_code' => null,
                $column => $timestamp,
            ];

            if ($model->usesTimestamps() && ! is_null($model->getUpdatedAtColumn())) {
                $updates[$model->getUpdatedAtColumn()] = $timestamp;
            }

            return $builder->update($updates);
        });
    }
}
