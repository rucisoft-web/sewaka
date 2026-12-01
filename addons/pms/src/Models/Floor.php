<?php

namespace Sewaka\Pms\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Sewaka\Core\Support\Concerns\HasOptimisticLock;
use Sewaka\Core\Tenancy\BelongsToHotel;

class Floor extends Model
{
    use BelongsToHotel, HasOptimisticLock, HasUlids;

    protected $table = 'pms_floors';

    protected $fillable = ['code', 'name', 'sort_order'];

    protected $casts = ['sort_order' => 'integer', 'version' => 'integer'];
}
