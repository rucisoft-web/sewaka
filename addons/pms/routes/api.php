<?php

use Illuminate\Support\Facades\Route;
use Sewaka\Pms\Http\Controllers\AvailabilityController;
use Sewaka\Pms\Http\Controllers\FloorController;
use Sewaka\Pms\Http\Controllers\RoomController;
use Sewaka\Pms\Http\Controllers\RoomTypeController;

Route::get('room-types', [RoomTypeController::class, 'index'])->name('room-types.index');
Route::post('room-types', [RoomTypeController::class, 'store'])->middleware('sewaka.idempotent')->name('room-types.store');
Route::get('room-types/{id}', [RoomTypeController::class, 'show'])->name('room-types.show');
Route::patch('room-types/{id}', [RoomTypeController::class, 'update'])->name('room-types.update');

Route::get('floors', [FloorController::class, 'index'])->name('floors.index');
Route::post('floors', [FloorController::class, 'store'])->middleware('sewaka.idempotent')->name('floors.store');

Route::get('rooms', [RoomController::class, 'index'])->name('rooms.index');
Route::post('rooms', [RoomController::class, 'store'])->middleware('sewaka.idempotent')->name('rooms.store');
Route::get('rooms/{id}', [RoomController::class, 'show'])->name('rooms.show');
Route::patch('rooms/{id}', [RoomController::class, 'update'])->name('rooms.update');

Route::get('availability', [AvailabilityController::class, 'index'])->name('availability.index');
