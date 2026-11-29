<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $t) {
            $t->timestamp('recovery_opted_out_at')->nullable();
        });
        Schema::create('commerce_stores', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('provider');
            $t->string('domain');
            $t->text('webhook_secret');
            $t->boolean('enabled')->default(true);
            $t->timestamp('last_event_at')->nullable();
            $t->timestamps();
        });
        Schema::create('commerce_carts', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('commerce_store_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('order_session_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $t->string('external_id');
            $t->string('phone', 25)->nullable();
            $t->string('customer_name')->nullable();
            $t->string('status')->default('active');
            $t->json('items');
            $t->unsignedBigInteger('total')->default(0);
            $t->string('currency', 3)->default('INR');
            $t->text('checkout_url')->nullable();
            $t->timestamp('consented_at')->nullable();
            $t->timestamp('opted_out_at')->nullable();
            $t->timestamp('activity_at');
            $t->timestamp('converted_at')->nullable();
            $t->timestamps();
            $t->unique(['commerce_store_id', 'external_id']);
            $t->index(['status', 'activity_at']);
            $t->index(['company_id', 'phone']);
        });
        Schema::create('commerce_store_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('commerce_store_id')->constrained()->cascadeOnDelete();
            $t->string('event_id', 150);
            $t->string('topic', 80);
            $t->string('digest', 64);
            $t->timestamps();
            $t->unique(['commerce_store_id', 'event_id']);
        });
        Schema::create('cart_recovery_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('commerce_cart_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('status');
            $t->string('reason')->nullable();
            $t->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('recovery_opted_out_at'));
        Schema::dropIfExists('cart_recovery_attempts');
        Schema::dropIfExists('commerce_store_events');
        Schema::dropIfExists('commerce_carts');
        Schema::dropIfExists('commerce_stores');
    }
};
