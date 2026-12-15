<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\DB;

/**
 * Ensures mass soft-delete clears active uniqueness keys on customer_labels.
 */
class ArchiveCustomerLabelOnSoftDeleteScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        //
    }

    public function extend(Builder $builder): void
    {
        $builder->onDelete(function (Builder $builder) {
            /** @var \App\Models\CustomerLabel $model */
            $model = $builder->getModel();
            $column = $model->getDeletedAtColumn();
            $timestamp = $model->freshTimestampString();

            $updates = [
                'deleted_customer_label' => DB::raw('COALESCE(deleted_customer_label, customer_label)'),
                'customer_label' => null,
                'deleted_station_id' => DB::raw('COALESCE(deleted_station_id, station_id)'),
                'station_id' => null,
                $column => $timestamp,
            ];

            if ($model->usesTimestamps() && ! is_null($model->getUpdatedAtColumn())) {
                $updates[$model->getUpdatedAtColumn()] = $timestamp;
            }

            return $builder->update($updates);
        });
    }
}
