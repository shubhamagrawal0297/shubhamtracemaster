<?php

namespace App\Models\Concerns;

trait ArchivesWipCodeOnSoftDelete
{
    protected function runSoftDelete()
    {
        $query = $this->setKeysForSaveQuery($this->newModelQuery());

        $time = $this->freshTimestamp();

        $columns = [$this->getDeletedAtColumn() => $this->fromDateTime($time)];

        if ($this->wip_code !== null) {
            $columns['deleted_wip_code'] = $this->deleted_wip_code ?? $this->wip_code;
            $columns['wip_code'] = null;

            $this->deleted_wip_code = $columns['deleted_wip_code'];
            $this->wip_code = null;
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
