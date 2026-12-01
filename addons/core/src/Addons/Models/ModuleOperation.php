<?php

namespace Sewaka\Core\Addons\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ModuleOperation extends Model
{
    use HasUlids;

    protected $table = 'module_operations';

    protected $guarded = [];

    protected $casts = [
        'target_codes' => 'array',
        'plan' => 'array',
        'steps' => 'array',
        'keep_data' => 'boolean',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function stepDone(string $key): bool
    {
        return in_array($key, $this->steps ?? [], true);
    }

    public function markStep(string $key): void
    {
        $steps = $this->steps ?? [];
        $steps[] = $key;
        $this->steps = $steps;
        $this->save();
    }
}
