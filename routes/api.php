<?php

use Illuminate\Support\Facades\Route;

/*
| Rute /api/v1. Endpoint Core (pengguna, peran, dsb.) menyusul di PR berikutnya;
| setiap addon mendaftarkan rutenya sendiri dari service provider-nya.
*/
Route::get('/ping', fn () => ['ok' => true, 'app' => 'sewaka'])->name('api.ping');
