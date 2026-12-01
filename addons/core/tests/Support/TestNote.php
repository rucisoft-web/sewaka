<?php

namespace Sewaka\Core\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Sewaka\Core\Support\Concerns\HasOptimisticLock;
use Sewaka\Core\Tenancy\BelongsToHotel;

/** Model contoh untuk menguji pembatasan hotel dan optimistic locking. */
class TestNote extends Model
{
    use BelongsToHotel, HasOptimisticLock, HasUlids;

    protected $table = 'test_notes';

    protected $guarded = ['id'];
}
