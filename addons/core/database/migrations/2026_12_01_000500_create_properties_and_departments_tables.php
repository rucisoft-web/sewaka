<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Struktur organisasi minimum untuk cakupan hak akses (§11.2). API organisasi menyusul. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->string('code', 20);
            $table->string('name', 150);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->unique(['hotel_id', 'code']);
            $table->unique(['hotel_id', 'id']);
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->ulid('parent_id')->nullable();
            $table->ulid('property_id')->nullable();
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('cost_center_code', 30)->nullable();
            $table->string('path', 1000); // '/<id leluhur>/.../<id sendiri>/'
            $table->unsignedTinyInteger('depth')->default(0);
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->unique(['hotel_id', 'code']);
            $table->unique(['hotel_id', 'id']);
            $table->foreign(['hotel_id', 'parent_id'])->references(['hotel_id', 'id'])->on('departments');
            $table->foreign(['hotel_id', 'property_id'])->references(['hotel_id', 'id'])->on('properties');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
        Schema::dropIfExists('properties');
    }
};
