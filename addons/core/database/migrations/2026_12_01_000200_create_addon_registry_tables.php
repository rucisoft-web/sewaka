<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Registry addon gaya Odoo (§2.5, §11.9): padanan ir_module_module & ir_model_data. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->string('code', 40)->primary();
            $table->string('number', 5)->nullable();
            $table->string('name', 100);
            $table->string('summary', 255)->nullable();
            $table->string('category', 100)->nullable();
            $table->boolean('application')->default(false);
            $table->string('author', 100)->nullable();
            $table->string('icon_path', 255)->nullable();
            $table->string('path', 500);
            $table->string('available_version', 20);
            $table->string('installed_version', 20)->nullable();
            $table->enum('state', ['uninstalled', 'uninstallable', 'to_install', 'installed', 'to_upgrade', 'to_remove', 'failed'])->default('uninstalled');
            $table->string('state_reason', 500)->nullable();
            $table->boolean('auto_install')->default(false);
            $table->boolean('user_uninstallable')->default(true);
            $table->boolean('data_retained')->default(false);
            $table->json('manifest');
            $table->char('manifest_hash', 64);
            $table->dateTime('installed_at', 6)->nullable();
            $table->dateTime('upgraded_at', 6)->nullable();
            $table->dateTime('uninstalled_at', 6)->nullable();
            $table->dateTime('purged_at', 6)->nullable();
            $table->string('archive_ref', 500)->nullable();
            $table->dateTime('scanned_at', 6);
            $table->index('state');
        });

        Schema::create('module_dependencies', function (Blueprint $table) {
            $table->string('module_code', 40);
            $table->string('depends_on', 40);
            $table->primary(['module_code', 'depends_on']);
            $table->index('depends_on');
            $table->foreign('module_code')->references('code')->on('modules')->cascadeOnDelete();
        });

        Schema::create('hotel_modules', function (Blueprint $table) {
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->string('module_code', 40);
            $table->boolean('enabled')->default(false);
            $table->dateTime('enabled_at', 6)->nullable();
            $table->dateTime('disabled_at', 6)->nullable();
            $table->ulid('updated_by')->nullable();
            $table->primary(['hotel_id', 'module_code']);
            $table->foreign('module_code')->references('code')->on('modules');
        });

        Schema::create('module_data', function (Blueprint $table) {
            $table->id();
            $table->string('module_code', 40);
            $table->string('external_id', 150);
            $table->string('table_name', 64);
            $table->string('record_id', 64);
            $table->ulid('hotel_id')->nullable();
            $table->string('hotel_key', 26)->default('');  // '' = global; dipakai untuk unique
            $table->boolean('noupdate')->default(false);
            $table->char('checksum', 64);
            $table->timestamps(6);
            $table->unique(['module_code', 'external_id', 'hotel_key']);
            $table->index(['table_name', 'record_id']);
        });

        Schema::create('module_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->enum('type', ['install', 'upgrade', 'uninstall', 'purge']);
            $table->json('target_codes');
            $table->json('plan');
            $table->char('plan_hash', 64);
            $table->boolean('keep_data')->nullable();
            $table->enum('status', ['planned', 'pending_approval', 'queued', 'running', 'succeeded', 'failed', 'cancelled']);
            $table->json('steps')->nullable();
            $table->ulid('approval_request_id')->nullable();
            $table->string('requested_by', 64)->nullable(); // ULID user atau 'cli'
            $table->string('reason', 1000)->nullable();
            $table->text('error')->nullable();
            $table->timestamps(6);
            $table->dateTime('started_at', 6)->nullable();
            $table->dateTime('finished_at', 6)->nullable();
            $table->index(['status', 'created_at']);
        });

        Schema::create('system_state', function (Blueprint $table) {
            $table->string('key', 80)->primary();
            $table->json('value');
            $table->dateTime('updated_at', 6);
        });
    }

    public function down(): void
    {
        foreach (['system_state', 'module_operations', 'module_data', 'hotel_modules', 'module_dependencies', 'modules'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
