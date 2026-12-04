<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dk_payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('order_id', 50)->unique()->comment('Sent to the provider, e.g. DK-01J...');
            $table->string('type', 60)->comment('Payable type registered by the app, e.g. siakad.tagihan');
            $table->string('payable_id', 64);
            $table->unsignedBigInteger('amount')->comment('Whole rupiah');
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 20)->default('pending')->index()
                ->comment('pending | capture | settlement | deny | cancel | expire | failure | refund | partial_refund');
            $table->string('fraud_status', 20)->nullable();
            $table->string('payment_type', 40)->nullable()->comment('Method chosen at the provider, e.g. bank_transfer, qris');
            $table->string('provider', 20)->default('midtrans');
            $table->string('provider_transaction_id', 64)->nullable();
            $table->string('snap_token', 100)->nullable();
            $table->text('redirect_url')->nullable();
            $table->text('return_url')->nullable()->comment('Where the payer goes back to in the app');
            $table->string('description')->nullable();
            $table->json('customer')->nullable();
            $table->json('items')->nullable();
            $table->json('notification')->nullable()->comment('Last provider notification or status answer, as received');
            $table->string('note', 40)->nullable()->comment('Last problem, e.g. amount_mismatch');
            $table->foreignId('user_id')->nullable()->index();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable()->comment('When the app was told (paid callback ran)');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['type', 'payable_id']);
        });

        Schema::create('dk_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('dk_payment_transactions')->cascadeOnDelete();
            $table->string('source', 20)->comment('start | notification | return | check | schedule | manual');
            $table->string('status', 20)->nullable();
            $table->string('note', 40)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dk_payment_events');
        Schema::dropIfExists('dk_payment_transactions');
    }
};
