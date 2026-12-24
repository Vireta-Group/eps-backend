<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Module 15 (Event Management) - Phase 3A: Ticket Management
     * Ticket types with pricing/discounts/early-bird/group/student/staff rules,
     * promo codes, orders and items, issued tickets with unique QR/barcode,
     * gate scans, refunds, transfers and payment attempts.
     */
    public function up(): void
    {
        Schema::create('event_ticket_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->decimal('price', 14, 2)->default(0);
            $table->decimal('online_price', 14, 2)->nullable();
            $table->unsignedInteger('total_quantity')->default(0);
            $table->unsignedInteger('sold_quantity')->default(0);
            $table->unsignedInteger('reserved_quantity')->default(0);
            $table->timestampTz('sale_start_at')->nullable();
            $table->timestampTz('sale_end_at')->nullable();
            $table->timestampTz('early_bird_deadline')->nullable();
            $table->decimal('early_bird_price', 14, 2)->nullable();
            $table->unsignedInteger('group_min_quantity')->nullable();
            $table->decimal('group_discount_percent', 5, 2)->nullable();
            $table->decimal('student_discount_percent', 5, 2)->nullable();
            $table->decimal('staff_discount_percent', 5, 2)->nullable();
            $table->jsonb('benefits')->nullable();
            $table->boolean('is_refundable')->default(false);
            $table->boolean('is_transferable')->default(false);
            $table->unsignedInteger('min_age')->nullable();
            $table->unsignedInteger('max_age')->nullable();
            $table->jsonb('allowed_gate_ids')->nullable();
            $table->boolean('is_fast_lane')->default(false);
            $table->string('status', 20)->default('active'); // active|sold_out|expired
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['tenant_id', 'event_id', 'is_active']);
        });

        Schema::create('event_promo_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('ticket_type_id')->nullable()->constrained('event_ticket_types')->nullOnDelete();
            $table->string('code', 50);
            $table->string('description', 200)->nullable();
            $table->string('discount_type', 20)->default('percentage'); // fixed|percentage
            $table->decimal('discount_value', 14, 2)->default(0);
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestampTz('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'event_id', 'is_active']);
        });

        Schema::create('event_ticket_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('order_number', 40);
            $table->string('public_token', 80)->unique();
            $table->foreignUuid('buyer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('buyer_type', 20)->default('public'); // public|student|staff
            $table->string('buyer_name', 150);
            $table->string('buyer_email', 150)->nullable();
            $table->string('buyer_phone', 30)->nullable();
            $table->string('channel', 20)->default('online'); // online|counter
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->foreignUuid('promo_code_id')->nullable()->constrained('event_promo_codes')->nullOnDelete();
            $table->string('promo_code', 50)->nullable();
            $table->string('payment_status', 20)->default('pending'); // pending|paid|failed|cancelled|expired|refunded|partially_refunded
            $table->string('payment_method', 30)->nullable(); // bkash|nagad|card|bank_transfer|cash
            $table->string('transaction_id', 120)->nullable();
            $table->string('gateway_reference', 120)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('ordered_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->foreignUuid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('refunded_amount', 14, 2)->default(0);
            $table->unsignedInteger('download_count')->default(0);
            $table->timestampTz('last_downloaded_at')->nullable();
            $table->timestampTz('emailed_at')->nullable();
            $table->timestampTz('sms_sent_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'order_number']);
            $table->index(['tenant_id', 'event_id', 'payment_status']);
            $table->index(['tenant_id', 'event_id', 'channel']);
            $table->index(['tenant_id', 'event_id', 'payment_method']);
            $table->index(['tenant_id', 'buyer_email']);
            $table->index(['tenant_id', 'buyer_phone']);
        });

        Schema::create('event_ticket_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('event_ticket_orders')->cascadeOnDelete();
            $table->foreignUuid('ticket_type_id')->constrained('event_ticket_types')->restrictOnDelete();
            $table->string('ticket_type_name', 150);
            $table->unsignedInteger('quantity');
            $table->decimal('base_price', 14, 2)->default(0);
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->boolean('early_bird_applied')->default(false);
            $table->jsonb('pricing_breakdown')->nullable();
            $table->timestampsTz();

            $table->index(['order_id']);
            $table->index(['ticket_type_id']);
        });

        Schema::create('event_issued_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('event_ticket_orders')->cascadeOnDelete();
            $table->foreignUuid('order_item_id')->constrained('event_ticket_order_items')->cascadeOnDelete();
            $table->foreignUuid('ticket_type_id')->constrained('event_ticket_types')->restrictOnDelete();
            $table->string('ticket_number', 50);
            $table->string('qr_code', 255)->unique();
            $table->string('barcode', 80)->nullable();
            $table->string('holder_name', 150);
            $table->string('holder_email', 150)->nullable();
            $table->string('holder_phone', 30)->nullable();
            $table->string('seat_number', 30)->nullable();
            $table->string('status', 20)->default('active'); // active|used|revoked|cancelled|expired
            $table->unsignedInteger('scan_count')->default(0);
            $table->timestampTz('last_scanned_at')->nullable();
            $table->unsignedInteger('transfer_count')->default(0);
            $table->timestampTz('transferred_at')->nullable();
            $table->unsignedInteger('reissue_count')->default(0);
            $table->timestampTz('last_reissued_at')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'ticket_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['order_id']);
            $table->index(['ticket_type_id']);
            $table->index(['tenant_id', 'holder_email']);
            $table->index(['tenant_id', 'holder_phone']);
        });

        Schema::create('event_ticket_scans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('ticket_id')->nullable()->constrained('event_issued_tickets')->nullOnDelete();
            $table->foreignUuid('gate_id')->nullable()->constrained('event_entry_gates')->nullOnDelete();
            $table->string('gate_name', 120)->nullable();
            $table->string('scanned_code', 255)->nullable();
            $table->string('result', 20); // valid|invalid|already_used|wrong_event|expired
            $table->date('entry_day')->nullable();
            $table->foreignUuid('scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('device_info', 255)->nullable();
            $table->boolean('is_offline_sync')->default(false);
            $table->timestampTz('offline_captured_at')->nullable();
            $table->timestampTz('scanned_at');
            $table->string('message', 255)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'event_id', 'scanned_at']);
            $table->index(['tenant_id', 'event_id', 'result']);
            $table->index(['ticket_id', 'entry_day']);
            $table->index(['tenant_id', 'gate_id']);
        });

        Schema::create('event_ticket_refunds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('event_ticket_orders')->cascadeOnDelete();
            $table->string('refund_number', 40);
            $table->decimal('amount', 14, 2)->default(0);
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending'); // pending|approved|processed|rejected|cancelled
            $table->string('payment_method', 30)->nullable();
            $table->string('transaction_id', 120)->nullable();
            $table->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('processed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'refund_number']);
            $table->index(['tenant_id', 'event_id', 'status']);
            $table->index(['order_id']);
        });

        Schema::create('event_ticket_transfers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('ticket_id')->constrained('event_issued_tickets')->cascadeOnDelete();
            $table->string('from_name', 150)->nullable();
            $table->string('from_email', 150)->nullable();
            $table->string('from_phone', 30)->nullable();
            $table->string('to_name', 150);
            $table->string('to_email', 150)->nullable();
            $table->string('to_phone', 30)->nullable();
            $table->foreignUuid('transferred_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('transferred_at');
            $table->timestampsTz();

            $table->index(['ticket_id']);
            $table->index(['tenant_id', 'event_id']);
        });

        Schema::create('event_ticket_payment_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('order_id')->constrained('event_ticket_orders')->cascadeOnDelete();
            $table->string('method', 30)->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('status', 20)->default('initiated'); // initiated|success|failed
            $table->string('transaction_id', 120)->nullable();
            $table->string('gateway_reference', 120)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestampTz('attempted_at');
            $table->timestampsTz();

            $table->index(['order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_ticket_payment_attempts');
        Schema::dropIfExists('event_ticket_transfers');
        Schema::dropIfExists('event_ticket_refunds');
        Schema::dropIfExists('event_ticket_scans');
        Schema::dropIfExists('event_issued_tickets');
        Schema::dropIfExists('event_ticket_order_items');
        Schema::dropIfExists('event_ticket_orders');
        Schema::dropIfExists('event_promo_codes');
        Schema::dropIfExists('event_ticket_types');
    }
};
