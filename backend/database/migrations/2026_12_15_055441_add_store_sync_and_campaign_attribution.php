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
        Schema::table('commerce_stores', function (Blueprint $table) {
            $table->text('credentials')->nullable();
            $table->boolean('catalog_sync_enabled')->default(false);
            $table->timestamp('catalog_synced_at')->nullable();
            $table->text('catalog_error')->nullable();
            $table->json('sync_cursor')->nullable();
            $table->timestamp('webhooks_installed_at')->nullable();
            $table->text('webhook_error')->nullable();
        });
        Schema::create('commerce_store_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commerce_store_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->timestamp('source_updated_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['commerce_store_id', 'external_id']);
        });
        Schema::create('marketing_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('commerce_cart_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('token', 48)->unique();
            $table->text('destination');
            $table->timestamp('expires_at');
            $table->timestamps();
        });
        Schema::create('marketing_clicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketing_link_id')->constrained()->cascadeOnDelete();
            $table->uuid('token')->unique();
            $table->timestamp('created_at')->index();
        });
        Schema::create('commerce_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commerce_store_id')->constrained()->cascadeOnDelete();
            $table->string('external_order_id', 150);
            $table->foreignId('marketing_click_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->string('currency', 3);
            $table->timestamp('paid_at');
            $table->timestamp('source_updated_at');
            $table->timestamps();
            $table->unique(['commerce_store_id', 'external_order_id']);
        });
        Schema::create('campaign_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount');
            $table->date('spent_on');
            $table->timestamps();
            $table->unique(['campaign_id', 'currency', 'spent_on']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_costs');
        Schema::dropIfExists('commerce_attributions');
        Schema::dropIfExists('marketing_clicks');
        Schema::dropIfExists('marketing_links');
        Schema::dropIfExists('commerce_store_products');
        Schema::table('commerce_stores', fn (Blueprint $table) => $table->dropColumn(['credentials', 'catalog_sync_enabled', 'catalog_synced_at', 'catalog_error', 'sync_cursor', 'webhooks_installed_at', 'webhook_error']));
    }
};
