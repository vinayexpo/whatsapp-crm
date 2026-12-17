<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->json('support_settings')->nullable());
        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('marketing_opted_out_at')->nullable();
            $table->timestamp('marketing_consented_at')->nullable();
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('waiting_since')->nullable();
            $table->timestamp('first_inbound_at')->nullable();
            $table->timestamp('first_agent_reply_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
        });
        Schema::table('api_connections', fn (Blueprint $table) => $table->text('registration_pin')->nullable());
        Schema::table('messages', function (Blueprint $table) {
            $table->json('interactive_flow')->nullable();
            $table->enum('status', ['pending', 'sent', 'delivered', 'read', 'failed'])->default('sent')->change();
        });
        Schema::table('whatsapp_flows', fn (Blueprint $table) => $table->json('definition')->nullable());
        Schema::create('conversation_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->json('mentions')->nullable();
            $table->timestamps();
        });
        Schema::create('conversation_presence', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('typing')->default(false);
            $table->timestamp('last_seen_at')->index();
            $table->primary(['conversation_id', 'user_id']);
        });
        Schema::create('drip_sequences', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('status')->default('draft');
            $table->string('keyword')->nullable();
            $table->json('steps');
            $table->timestamps();
        });
        Schema::create('drip_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drip_sequence_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('step')->default(0);
            $table->json('campaign_ids')->nullable();
            $table->string('status')->default('active');
            $table->string('stop_reason')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('due_at')->index();
            $table->foreignId('campaign_recipient_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['drip_sequence_id', 'conversation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drip_enrollments');
        Schema::dropIfExists('drip_sequences');
        Schema::dropIfExists('conversation_notes');
        Schema::dropIfExists('conversation_presence');
        Schema::table('api_connections', fn (Blueprint $table) => $table->dropColumn('registration_pin'));
        DB::table('messages')->where('status', 'pending')->update(['status' => 'failed']);
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('interactive_flow');
            $table->enum('status', ['sent', 'delivered', 'read', 'failed'])->default('sent')->change();
        });
        Schema::table('whatsapp_flows', fn (Blueprint $table) => $table->dropColumn('definition'));
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn(['waiting_since', 'first_inbound_at', 'first_agent_reply_at', 'resolved_at']));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn(['marketing_opted_out_at', 'marketing_consented_at']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('support_settings'));
    }
};
