<?php

namespace Sewaka\Pms\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Sewaka\Core\Support\Concerns\HasOptimisticLock;
use Sewaka\Core\Tenancy\BelongsToHotel;

class RoomType extends Model
{
    use BelongsToHotel, HasOptimisticLock, HasUlids;

    protected $table = 'pms_room_types';

    protected $fillable = [
        'code', 'name', 'description', 'max_adults', 'max_children', 'max_occupancy',
        'bed_type', 'is_virtual', 'sort_order', 'active',
    ];

    protected $casts = [
        'max_adults' => 'integer',
        'max_children' => 'integer',
        'max_occupancy' => 'integer',
        'is_virtual' => 'boolean',
        'sort_order' => 'integer',
        'active' => 'boolean',
        'version' => 'integer',
    ];

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }
}
