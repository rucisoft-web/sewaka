<?php

namespace Sewaka\Core\Addons\Models;

use Illuminate\Database\Eloquent\Model;

/** Baris registry addon (padanan ir.module.module). */
class Module extends Model
{
    protected $table = 'modules';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'manifest' => 'array',
        'application' => 'boolean',
        'auto_install' => 'boolean',
        'user_uninstallable' => 'boolean',
        'data_retained' => 'boolean',
    ];

    public const INSTALLED_STATES = ['installed', 'to_upgrade', 'to_remove'];

    public function isInstalled(): bool
    {
        return in_array($this->state, self::INSTALLED_STATES, true);
    }
}
