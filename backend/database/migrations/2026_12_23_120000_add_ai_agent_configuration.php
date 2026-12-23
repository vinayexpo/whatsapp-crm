<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->json('agent_settings')->nullable());
        Schema::table('conversations', function (Blueprint $table) {
            $table->json('agent_booking_offer')->nullable();
            $table->timestamp('agent_paused_at')->nullable();
        });
        Schema::create('ai_agent_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('action', 40);
            $table->string('outcome', 40);
            $table->timestamps();
            $table->index(['company_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_runs');
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn(['agent_paused_at', 'agent_booking_offer']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('agent_settings'));
    }
};
