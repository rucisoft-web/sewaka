<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Maker-checker (§6, §11.6). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->nullable()->constrained('hotels'); // NULL = berlaku untuk semua hotel
            $table->string('action_code', 120);
            $table->string('checker_permission', 120);
            $table->unsignedTinyInteger('required_approvals')->default(1);
            $table->decimal('threshold_amount', 18, 2)->nullable(); // NULL = selalu butuh persetujuan
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('expires_after_minutes')->default(1440);
            $table->string('description', 500)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->ulid('created_by')->nullable();
            $table->ulid('updated_by')->nullable();
            $table->index(['action_code', 'status']);
            $table->foreign('checker_permission')->references('code')->on('permissions');
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->ulid('policy_id')->nullable();
            $table->string('action_code', 120);
            $table->string('module_code', 40);
            $table->string('checker_permission', 120)->nullable();
            $table->string('subject_type', 100);
            $table->string('subject_id', 64);
            $table->ulid('department_id')->nullable();
            $table->foreignUlid('maker_user_id')->constrained('users');
            $table->ulid('beneficiary_user_id')->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->json('payload');
            $table->char('payload_hash', 64);
            $table->string('reason', 1000)->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'expired', 'cancelled', 'executed', 'failed'])->default('pending');
            $table->unsignedTinyInteger('approvals_count')->default(0);
            $table->unsignedTinyInteger('required_approvals')->default(1);
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->dateTime('executed_at', 6)->nullable();
            $table->string('failure_message', 1000)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps(6);
            $table->index(['hotel_id', 'status', 'action_code', 'created_at'], 'ix_ar_queue');
            $table->index(['subject_type', 'subject_id']);
            $table->index(['maker_user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('approval_decisions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('approval_request_id')->constrained('approval_requests');
            $table->foreignUlid('checker_user_id')->constrained('users');
            $table->ulid('via_delegation_id')->nullable(); // FK menyusul bersama tabel delegations
            $table->enum('decision', ['approve', 'reject']);
            $table->string('comment', 1000)->nullable();
            $table->char('payload_hash_seen', 64);
            $table->dateTime('decided_at', 6);
            $table->unique(['approval_request_id', 'checker_user_id']); // satu orang satu suara
        });

        if (DB::getDriverName() === 'mysql') {
            // Lapis kedua: checker tidak boleh sama dengan maker walau service dilewati.
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER trg_approval_checker_not_maker BEFORE INSERT ON approval_decisions FOR EACH ROW
                BEGIN
                    IF EXISTS (SELECT 1 FROM approval_requests r WHERE r.id = NEW.approval_request_id AND r.maker_user_id = NEW.checker_user_id) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'checker must differ from maker';
                    END IF;
                END
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_approval_checker_not_maker');
        }
        Schema::dropIfExists('approval_decisions');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_policies');
    }
};
