<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Audit append-only dengan rantai hash per hotel (§7, §11.8). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->ulid('hotel_id')->nullable();
            $table->string('module_code', 40);
            $table->string('action', 120);
            $table->enum('actor_type', ['user', 'service', 'system']);
            $table->ulid('actor_user_id')->nullable();
            $table->ulid('on_behalf_of_user_id')->nullable();
            $table->ulid('service_client_id')->nullable();
            $table->string('subject_type', 100)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->json('changes')->nullable();
            $table->char('before_hash', 64)->nullable();
            $table->char('after_hash', 64)->nullable();
            $table->string('reason', 1000)->nullable();
            $table->ulid('approval_request_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->dateTime('occurred_at', 6);
            $table->char('prev_hash', 64);
            $table->char('row_hash', 64);
            $table->index(['hotel_id', 'occurred_at']);
            $table->index(['subject_type', 'subject_id', 'occurred_at']);
            $table->index(['actor_user_id', 'occurred_at']);
            $table->index(['hotel_id', 'action', 'occurred_at']);
        });

        Schema::create('audit_chain_heads', function (Blueprint $table) {
            $table->string('chain_key', 30)->primary(); // hotel_id atau 'platform'
            $table->unsignedBigInteger('last_id');
            $table->char('last_hash', 64);
            $table->dateTime('updated_at', 6);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER trg_audit_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'");
            DB::unprepared("CREATE TRIGGER trg_audit_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS trg_audit_no_delete');
        }

        Schema::dropIfExists('audit_chain_heads');
        Schema::dropIfExists('audit_logs');
    }
};
