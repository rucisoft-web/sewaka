<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Transactional outbox, inbox, dan kunci idempotensi (§8, §11.8). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->id();
            $table->ulid('message_id')->unique();
            $table->ulid('hotel_id')->nullable();
            $table->string('module_code', 40);
            $table->string('event_type', 120);
            $table->unsignedSmallInteger('event_version')->default(1);
            $table->string('aggregate_type', 100);
            $table->string('aggregate_id', 64);
            $table->json('payload');
            $table->json('headers')->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->string('causation_id', 64)->nullable();
            $table->dateTime('occurred_at', 6);
            $table->dateTime('available_at', 6);
            $table->enum('status', ['pending', 'dispatched'])->default('pending');
            $table->dateTime('dispatched_at', 6)->nullable();
            $table->index(['status', 'available_at', 'id']);
            $table->index(['aggregate_type', 'aggregate_id', 'id']);
        });

        Schema::create('outbox_deliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('message_id');
            $table->string('consumer', 120);
            $table->enum('status', ['pending', 'retrying', 'delivered', 'dead'])->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('delivered_at', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['message_id', 'consumer']);
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::create('inbox_messages', function (Blueprint $table) {
            $table->string('consumer', 120);
            $table->string('message_id', 100);
            $table->dateTime('processed_at', 6);
            $table->primary(['consumer', 'message_id']);
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->enum('principal_type', ['user', 'service']);
            $table->string('principal_id', 64);
            $table->string('idem_key', 128);
            $table->ulid('hotel_id')->nullable();
            $table->string('method', 10);
            $table->string('path', 500);
            $table->char('request_hash', 64);
            $table->enum('status', ['processing', 'completed']);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->dateTime('locked_until', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('expires_at', 6);
            $table->unique(['principal_type', 'principal_id', 'idem_key']);
            $table->index('expires_at');
        });

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->foreignUlid('hotel_id')->constrained('hotels');
            $table->string('doc_type', 30);
            $table->string('period_key', 10);
            $table->unsignedBigInteger('next_value')->default(1);
            $table->dateTime('updated_at', 6);
            $table->primary(['hotel_id', 'doc_type', 'period_key']);
        });
    }

    public function down(): void
    {
        foreach (['document_sequences', 'idempotency_keys', 'inbox_messages', 'outbox_deliveries', 'outbox_messages'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
