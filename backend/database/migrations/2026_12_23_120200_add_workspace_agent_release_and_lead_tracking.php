<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_agent_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('settings');
            $table->timestamps();
            $table->index(['company_id', 'id']);
        });
        Schema::create('workspace_agent_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('role', 20);
            $table->longText('steps');
            $table->timestamps();
        });
        Schema::table('meta_lead_receipts', function (Blueprint $table) {
            $table->string('meta_ad_id', 30)->nullable();
            $table->string('meta_campaign_id', 30)->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->index(['company_id', 'meta_campaign_id']);
        });
    }

    public function down(): void
    {
        Schema::table('meta_lead_receipts', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'meta_campaign_id']);
            $table->dropColumn(['meta_ad_id', 'meta_campaign_id', 'assigned_at']);
        });
        Schema::dropIfExists('workspace_agent_scenarios');
        Schema::dropIfExists('workspace_agent_releases');
    }
};
