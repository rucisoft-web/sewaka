<?php

namespace Sewaka\Core\Support\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Sewaka\Core\Support\Exceptions\VersionConflictException;

/**
 * Optimistic locking dengan kolom `version` (spesifikasi §4.5).
 *
 * Setiap update menjadi UPDATE ... WHERE id = ? AND version = ? dan menaikkan
 * version. Bila tidak ada baris yang berubah, VersionConflictException
 * (dipetakan ke HTTP 409 version_conflict).
 *
 * @mixin Model
 */
trait HasOptimisticLock
{
    public static function bootHasOptimisticLock(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('version') === null) {
                $model->setAttribute('version', 1);
            }
        });
    }

    /** Pastikan klien mengedit versi terbaru (mis. dari header If-Match). */
    public function assertVersion(int $expected): static
    {
        if ((int) $this->getOriginal('version') !== $expected) {
            throw new VersionConflictException((int) $this->getOriginal('version'));
        }

        return $this;
    }

    protected function performUpdate(Builder $query)
    {
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $dirty = $this->getDirtyForUpdate();

        if (count($dirty) > 0) {
            $current = (int) $this->getOriginal('version');
            $dirty['version'] = $current + 1;

            $affected = $this->setKeysForSaveQuery($query)
                ->where('version', $current)
                ->update($dirty);

            if ($affected === 0) {
                throw new VersionConflictException(
                    (int) static::query()->withoutGlobalScopes()->whereKey($this->getKey())->value('version')
                );
            }

            $this->setAttribute('version', $current + 1);
            $this->refreshSavedAttributes();
            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        }

        return true;
    }
}
