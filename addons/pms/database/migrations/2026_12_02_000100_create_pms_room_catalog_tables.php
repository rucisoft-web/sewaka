<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pms_room_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('hotel_id');
            $table->string('code', 20);
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->unsignedTinyInteger('max_adults')->default(2);
            $table->unsignedTinyInteger('max_children')->default(0);
            $table->unsignedTinyInteger('max_occupancy')->default(2);
            $table->string('bed_type', 30)->nullable();
            $table->boolean('is_virtual')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->foreign('hotel_id')->references('id')->on('hotels');
            $table->unique(['hotel_id', 'code']);
        });

        Schema::create('pms_floors', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('hotel_id');
            $table->string('code', 10);
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->foreign('hotel_id')->references('id')->on('hotels');
            $table->unique(['hotel_id', 'code']);
        });

        Schema::create('pms_rooms', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulid('hotel_id');
            $table->string('number', 10);
            $table->ulid('room_type_id');
            $table->ulid('floor_id')->nullable();
            $table->json('features')->nullable();
            $table->ulid('connecting_room_id')->nullable();
            $table->boolean('is_smoking')->default(false);
            $table->enum('status_fo', ['vacant', 'occupied'])->default('vacant');
            $table->string('status_hk', 10)->default('VD'); // salinan baca dari Housekeeping (M09)
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->foreign('hotel_id')->references('id')->on('hotels');
            $table->foreign('room_type_id')->references('id')->on('pms_room_types');
            $table->foreign('floor_id')->references('id')->on('pms_floors');
            $table->unique(['hotel_id', 'number']);
            $table->index(['hotel_id', 'room_type_id', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pms_rooms');
        Schema::dropIfExists('pms_floors');
        Schema::dropIfExists('pms_room_types');
    }
};
