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
        Schema::table('paid_ad_campaigns', fn (Blueprint $table) => $table->json('published_objects')->nullable());
        Schema::create('paid_ad_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('name', 150);
            $table->string('state', 30)->default('DRAFT');
            $table->uuid('request_key');
            $table->string('request_hash', 64);
            $table->string('remote_id')->nullable();
            $table->json('specification')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['paid_ad_account_id', 'request_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('paid_ad_operations');
        Schema::table('paid_ad_campaigns', fn (Blueprint $table) => $table->dropColumn('published_objects'));
    }
};
