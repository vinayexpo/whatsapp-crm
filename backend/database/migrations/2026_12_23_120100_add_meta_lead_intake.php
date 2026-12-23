<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paid_ad_accounts', fn (Blueprint $table) => $table->longText('lead_settings')->nullable());
        Schema::create('meta_lead_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('paid_ad_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('page_id', 30);
            $table->string('form_id', 30);
            $table->string('lead_id', 30);
            $table->string('status', 24)->default('queued');
            $table->longText('lead_details')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'page_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_lead_receipts');
        Schema::table('paid_ad_accounts', fn (Blueprint $table) => $table->dropColumn('lead_settings'));
    }
};
