<?php

namespace Sewaka\Core\Domain\Organization;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    public function hotels(): HasMany
    {
        return $this->hasMany(Hotel::class);
    }
}
