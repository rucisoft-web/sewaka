<?php

return [
    /*
    | Berapa hari ke depan baris pms_inventory_daily disiapkan (spesifikasi PMS §4.2).
    | Perintah pms:inventory:extend dijalankan harian untuk menjaga horizon ini.
    */
    'inventory_horizon_days' => (int) env('PMS_INVENTORY_HORIZON_DAYS', 730),
];
