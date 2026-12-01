<?php

namespace Sewaka\Core\Organization;

use Illuminate\Support\Facades\DB;
use Sewaka\Core\Contracts\Organization\DepartmentDirectory;

class DatabaseDepartmentDirectory implements DepartmentDirectory
{
    public function idByCode(string $hotelId, string $code): ?string
    {
        return DB::table('departments')->where(['hotel_id' => $hotelId, 'code' => $code, 'status' => 'active'])->value('id');
    }

    public function isWithin(string $hotelId, string $departmentId, string $ancestorId): bool
    {
        if ($departmentId === $ancestorId) {
            return true;
        }
        $path = DB::table('departments')->where(['hotel_id' => $hotelId, 'id' => $departmentId])->value('path');

        return $path !== null && str_contains($path, '/'.$ancestorId.'/');
    }
}
