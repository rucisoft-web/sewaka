<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** RBAC + Pusat Hak Akses (§5, §11.4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->ulid('hotel_id')->nullable()->after('id'); // hotel "rumah"
            $table->enum('status', ['invited', 'active', 'suspended', 'revoked'])->default('invited')->after('password');
            $table->unsignedInteger('access_version')->default(1)->after('status');
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->string('code', 120)->primary();
            $table->string('module_code', 40)->index();
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->enum('risk_level', ['low', 'medium', 'high', 'critical'])->default('low');
            $table->boolean('delegable')->default(false);
            $table->enum('scope_type', ['hotel', 'department', 'self'])->default('department');
            $table->dateTime('deprecated_at', 6)->nullable();
            $table->timestamps(6);
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->nullable()->constrained('hotels'); // NULL = template sistem
            $table->string('hotel_key', 26)->default('~SYSTEM~'); // hotel_id atau '~SYSTEM~' (unik walau NULL)
            $table->string('code', 60);
            $table->string('name', 150);
            $table->string('description', 500)->nullable();
            $table->boolean('is_system')->default(false);
            $table->enum('kind', ['job', 'module_level', 'custom'])->default('custom');
            $table->string('module_code', 40)->nullable();
            $table->unsignedSmallInteger('rank')->nullable();
            $table->string('external_id', 150)->nullable()->unique();
            $table->ulid('template_role_id')->nullable();
            $table->enum('max_risk_level', ['low', 'medium', 'high', 'critical'])->default('low');
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->unique(['hotel_key', 'code']);
            $table->index(['module_code', 'kind', 'rank']);
        });

        Schema::create('role_inclusions', function (Blueprint $table) {
            $table->foreignUlid('parent_role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignUlid('child_role_id')->constrained('roles');
            $table->string('module_code', 40);
            $table->boolean('dormant')->default(false); // true bila modul di-uninstall
            $table->dateTime('created_at', 6);
            $table->ulid('created_by')->nullable();
            $table->primary(['parent_role_id', 'child_role_id']);
            $table->unique(['parent_role_id', 'module_code']); // satu level per modul per jabatan
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignUlid('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('permission_code', 120)->index();
            $table->dateTime('created_at', 6);
            $table->ulid('created_by')->nullable();
            $table->primary(['role_id', 'permission_code']);
            $table->foreign('permission_code')->references('code')->on('permissions');
        });

        Schema::create('user_role_scopes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->foreignUlid('user_id')->constrained('users');
            $table->foreignUlid('role_id')->constrained('roles');
            $table->ulid('property_id')->nullable();
            $table->ulid('department_id')->nullable();
            $table->dateTime('valid_from', 6);
            $table->dateTime('valid_until', 6)->nullable();
            $table->enum('status', ['pending_approval', 'active', 'revoked', 'expired', 'rejected', 'dormant'])->default('active');
            $table->enum('effect', ['grant', 'cap'])->default('grant');
            $table->string('reason', 500)->nullable();
            $table->ulid('approval_request_id')->nullable();
            $table->ulid('granted_by')->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->ulid('revoked_by')->nullable();
            $table->string('revoke_reason', 500)->nullable();
            $table->string('scope_key', 60); // '<property|*>:<department|*>'
            $table->unsignedTinyInteger('active_flag')->nullable(); // 1 saat pending/active; NULL selain itu
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->unique(['user_id', 'role_id', 'hotel_id', 'scope_key', 'effect', 'active_flag'], 'uq_urs_active');
            $table->index(['user_id', 'hotel_id', 'status', 'valid_until'], 'ix_urs_lookup');
            $table->index(['role_id', 'status']);
            $table->index(['status', 'valid_until']);
            $table->foreign(['hotel_id', 'property_id'])->references(['hotel_id', 'id'])->on('properties');
            $table->foreign(['hotel_id', 'department_id'])->references(['hotel_id', 'id'])->on('departments');
        });

        Schema::create('sod_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->nullable()->constrained('hotels'); // NULL = aturan grup
            $table->string('permission_a', 120)->index();
            $table->string('permission_b', 120)->index();
            $table->enum('mode', ['block', 'warn']);
            $table->string('description', 500)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sod_rules');
        Schema::dropIfExists('user_role_scopes');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('role_inclusions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['hotel_id', 'status', 'access_version']);
        });
    }
};
