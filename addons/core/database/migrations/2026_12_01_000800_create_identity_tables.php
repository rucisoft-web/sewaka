<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Identitas dan autentikasi (§9, §11.3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change(); // NULL selama status invited
            $table->string('username', 60)->nullable()->unique()->after('hotel_id');
            $table->text('phone')->nullable()->after('email'); // terenkripsi (PII)
            $table->string('employee_external_id', 64)->nullable();
            $table->enum('user_type', ['employee', 'contractor', 'system', 'platform'])->default('employee');
            $table->string('status_reason', 255)->nullable();
            $table->dateTime('status_changed_at', 6)->nullable();
            $table->dateTime('password_changed_at', 6)->nullable();
            $table->text('mfa_secret')->nullable();          // terenkripsi
            $table->dateTime('mfa_confirmed_at', 6)->nullable();
            $table->text('mfa_recovery_codes')->nullable();  // terenkripsi, berisi hash
            $table->boolean('mfa_required')->default(false); // dipaksa admin; selain itu dihitung dari risiko izin
            $table->dateTime('last_login_at', 6)->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->unsignedSmallInteger('failed_login_count')->default(0);
            $table->dateTime('locked_until', 6)->nullable();
            $table->string('locale', 10)->default('id');
            $table->dateTime('revoked_at', 6)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->unique(['hotel_id', 'employee_external_id']);
            $table->index(['hotel_id', 'status']);
        });

        Schema::table('sessions', function (Blueprint $table) {
            $table->ulid('active_hotel_id')->nullable()->after('user_id');
            $table->dateTime('mfa_verified_at', 6)->nullable()->after('user_agent');
        });

        Schema::create('user_assignments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->foreignUlid('user_id')->constrained('users');
            $table->ulid('department_id');
            $table->ulid('position_id')->nullable(); // FK menyusul bersama tabel positions
            $table->foreignUlid('supervisor_user_id')->nullable()->constrained('users');
            $table->boolean('is_primary')->default(true);
            $table->enum('source', ['manual', 'persona'])->default('manual');
            $table->dateTime('valid_from', 6);
            $table->dateTime('valid_until', 6)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->index(['user_id', 'valid_until']);
            $table->index(['hotel_id', 'supervisor_user_id']);
            $table->foreign(['hotel_id', 'department_id'])->references(['hotel_id', 'id'])->on('departments');
        });

        Schema::create('user_invitations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->foreignUlid('user_id')->constrained('users');
            $table->char('token_hash', 64)->unique(); // token mentah hanya ada di email/tautan
            $table->enum('channel', ['email', 'link']);
            $table->dateTime('expires_at', 6);
            $table->dateTime('accepted_at', 6)->nullable();
            $table->dateTime('revoked_at', 6)->nullable();
            $table->string('invited_by', 26);
            $table->timestamps(6);
            $table->index(['user_id', 'accepted_at']);
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->ulidMorphs('tokenable');
            $table->string('name', 100);
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->string('device_id', 100)->nullable();
            $table->dateTime('mfa_verified_at', 6)->nullable(); // untuk step-up MFA
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('auth_events', function (Blueprint $table) {
            $table->id();
            $table->ulid('user_id')->nullable();
            $table->string('username_attempted', 190)->nullable();
            $table->enum('event', ['login_ok', 'login_failed', 'locked', 'logout', 'mfa_ok', 'mfa_failed', 'password_reset', 'token_created', 'token_revoked']);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->dateTime('occurred_at', 6);
            $table->index(['user_id', 'occurred_at']);
            $table->index(['ip', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auth_events');
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('user_invitations');
        Schema::dropIfExists('user_assignments');
        Schema::table('sessions', fn (Blueprint $table) => $table->dropColumn(['active_hotel_id', 'mfa_verified_at']));
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['hotel_id', 'employee_external_id']);
            $table->dropIndex(['hotel_id', 'status']);
            $table->dropUnique(['username']);
            $table->dropColumn([
                'username', 'phone', 'employee_external_id', 'user_type', 'status_reason', 'status_changed_at', 'password_changed_at',
                'mfa_secret', 'mfa_confirmed_at', 'mfa_recovery_codes', 'mfa_required', 'last_login_at', 'last_login_ip',
                'failed_login_count', 'locked_until', 'locale', 'revoked_at', 'version', 'created_by', 'updated_by',
            ]);
        });
    }
};
