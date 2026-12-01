<?php

namespace Sewaka\Pms\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Sewaka\Core\Support\Concerns\HasOptimisticLock;
use Sewaka\Core\Tenancy\BelongsToHotel;

class Room extends Model
{
    use BelongsToHotel, HasOptimisticLock, HasUlids;

    /** Kode status kebersihan (spesifikasi VHP §5.2, dimiliki Housekeeping M09). */
    public const HK_STATUSES = ['VC', 'VCU', 'VD', 'OC', 'OD', 'ED', 'OOO', 'OM'];

    protected $table = 'pms_rooms';

    protected $fillable = [
        'number', 'room_type_id', 'floor_id', 'features', 'connecting_room_id', 'is_smoking', 'active',
    ];

    protected $casts = [
        'features' => 'array',
        'is_smoking' => 'boolean',
        'active' => 'boolean',
        'version' => 'integer',
    ];

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }
}
