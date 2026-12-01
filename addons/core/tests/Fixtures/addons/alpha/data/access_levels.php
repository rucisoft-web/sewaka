<?php

return [
    'module' => 'alpha',
    'permissions' => [
        'alpha.item.void.approve' => ['name' => 'Setujui void item', 'risk' => 'high'],
    ],
    'levels' => [
        'alpha.level_view' => ['name' => 'Lihat', 'rank' => 10, 'permissions' => ['alpha.item.view']],
        'alpha.level_staff' => ['name' => 'Staf', 'rank' => 20, 'permissions' => ['alpha.item.create', 'alpha.item.void.request']],
        'alpha.level_supervisor' => ['name' => 'Supervisor', 'rank' => 30, 'permissions' => ['alpha.item.void.approve']],
    ],
    'defaults_for_job_roles' => [
        'GM' => 'alpha.level_supervisor',
        'CASHIER' => 'alpha.level_staff',
        'AUDITOR' => 'alpha.level_view',
    ],
];
