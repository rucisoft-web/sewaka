<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Satu-satunya sumber ketersediaan: satu baris per hotel, tipe kamar, malam.
        Schema::create('pms_inventory_daily', function (Blueprint $table) {
            $table->ulid('hotel_id');
            $table->ulid('room_type_id');
            $table->date('night');
            $table->unsignedSmallInteger('total_rooms')->default(0);
            $table->unsignedSmallInteger('out_of_order')->default(0);
            $table->unsignedSmallInteger('sold')->default(0);
            $table->unsignedSmallInteger('blocked')->default(0);
            $table->unsignedSmallInteger('tentative_held')->default(0);
            $table->unsignedSmallInteger('overbook_limit')->default(0);
            $table->unsignedBigInteger('version')->default(1);
            $table->dateTime('updated_at', 6)->nullable();
            $table->primary(['hotel_id', 'room_type_id', 'night']);
            $table->index(['hotel_id', 'night']);
            $table->foreign('hotel_id')->references('id')->on('hotels');
            $table->foreign('room_type_id')->references('id')->on('pms_room_types');
        });

        // Tanpa CHECK kapasitas: menonaktifkan kamar yang sudah terjual sah membuat malam itu overbooked.
        // Batas kapasitas ditegakkan InventoryLedger saat menambah pemakaian.
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_inventory_daily');
    }
};
