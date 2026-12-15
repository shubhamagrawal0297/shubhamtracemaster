<?php

namespace App\Models\Concerns;

trait ArchivesCustomerLabelOnSoftDelete
{
    protected function runSoftDelete()
    {
        $query = $this->setKeysForSaveQuery($this->newModelQuery());

        $time = $this->freshTimestamp();

        $columns = [$this->getDeletedAtColumn() => $this->fromDateTime($time)];

        if ($this->customer_label !== null) {
            $columns['deleted_customer_label'] = $this->deleted_customer_label ?? $this->customer_label;
            $columns['customer_label'] = null;

            $this->deleted_customer_label = $columns['deleted_customer_label'];
            $this->customer_label = null;
        }

        if ($this->station_id !== null) {
            $columns['deleted_station_id'] = $this->deleted_station_id ?? $this->station_id;
            $columns['station_id'] = null;

            $this->deleted_station_id = $columns['deleted_station_id'];
            $this->station_id = null;
        }

        $this->{$this->getDeletedAtColumn()} = $time;

        if ($this->usesTimestamps() && ! is_null($this->getUpdatedAtColumn())) {
            $this->{$this->getUpdatedAtColumn()} = $time;

            $columns[$this->getUpdatedAtColumn()] = $this->fromDateTime($time);
        }

        $query->update($columns);

        $this->syncOriginalAttributes(array_keys($columns));

        $this->fireModelEvent('trashed', false);
    }
}
