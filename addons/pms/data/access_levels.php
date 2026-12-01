<?php

// Level akses PMS untuk Pusat Hak Akses Core (membuat-addon.md §7).
// Setiap izin masuk tepat satu level; level atas mencakup level di bawahnya.
return [
    'module' => 'pms',
    'permissions' => [
        'pms.room.view' => ['name' => 'Lihat tipe kamar, lantai, dan kamar', 'risk' => 'low'],
        'pms.availability.view' => ['name' => 'Lihat ketersediaan kamar', 'risk' => 'low'],
        'pms.reservation.overbook' => ['name' => 'Menerima reservasi melebihi kapasitas sampai batas overbooking', 'risk' => 'high'],
        'pms.room.manage' => ['name' => 'Kelola tipe kamar, lantai, dan kamar', 'risk' => 'medium'],
    ],
    'levels' => [
        'pms.level_view' => ['name' => 'Lihat', 'rank' => 10, 'permissions' => ['pms.room.view', 'pms.availability.view']],
        'pms.level_supervisor' => ['name' => 'Supervisor', 'rank' => 30, 'permissions' => ['pms.reservation.overbook']],
        'pms.level_manager' => ['name' => 'Manajer', 'rank' => 40, 'permissions' => ['pms.room.manage']],
    ],
    'defaults_for_job_roles' => [
        'GM' => 'pms.level_manager',
        'FO_MANAGER' => 'pms.level_manager',
        'CASHIER' => 'pms.level_view',
        'AUDITOR' => 'pms.level_view',
    ],
];
