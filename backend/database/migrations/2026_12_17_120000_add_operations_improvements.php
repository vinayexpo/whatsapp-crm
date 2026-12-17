<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_connections', function (Blueprint $t) {
            $t->timestamp('last_webhook_at')->nullable();
            $t->timestamp('last_inbound_at')->nullable();
            $t->timestamp('health_checked_at')->nullable();
            $t->json('health_details')->nullable();
        });
        Schema::table('campaign_recipients', function (Blueprint $t) {
            $t->unsignedInteger('recovery_count')->default(0);
            $t->timestamp('recovered_at')->nullable();
            $t->string('failure_kind')->nullable();
        });
        Schema::create('operation_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('kind');
            $t->unsignedBigInteger('subject_id');
            $t->json('details');
            $t->timestamp('created_at');
            $t->index(['company_id', 'created_at']);
        });
        Schema::create('workflow_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('automation_flow_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('chat_menu_flow_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->json('definition');
            $t->timestamps();
        });
        Schema::create('workflow_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('automation_flow_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('chat_menu_flow_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status');
            $t->json('steps');
            $t->timestamps();
            $t->index(['company_id', 'created_at']);
        });
        Schema::create('conversation_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason')->nullable();
            $t->unsignedInteger('business_seconds')->nullable();
            $t->boolean('reopened')->default(false);
            $t->index(['company_id', 'started_at']);
            $t->index(['conversation_id', 'ended_at']);
        });
        Schema::create('response_cycles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('waiting_at');
            $t->timestamp('replied_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->unsignedInteger('business_seconds')->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->index(['conversation_id', 'replied_at']);
            $t->index(['company_id', 'waiting_at']);
        });
        Schema::create('ai_operations_settings', function (Blueprint $t) {
            $t->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('enabled')->default(true);
            $t->unsignedInteger('monthly_requests')->default(10000);
            $t->unsignedInteger('max_output_tokens')->default(1000);
            $t->decimal('monthly_budget', 12, 4)->default(0);
            $t->decimal('input_rate', 12, 6)->default(0);
            $t->decimal('output_rate', 12, 6)->default(0);
            $t->timestamps();
        });
        Schema::create('ai_usage_records', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('chatbot_id')->nullable()->constrained()->nullOnDelete();
            $t->string('model');
            $t->string('status');
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->decimal('estimated_cost', 12, 6)->default(0);
            $t->text('question')->nullable();
            $t->text('answer')->nullable();
            $t->string('review')->nullable();
            $t->text('correction')->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['company_id', 'created_at']);
        });
        Schema::create('booking_services', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('timezone')->default('Asia/Kolkata');
            $t->unsignedInteger('duration_minutes')->default(30);
            $t->unsignedInteger('notice_minutes')->default(60);
            $t->json('hours');
            $t->json('holidays')->nullable();
            $t->boolean('active')->default(true);
            $t->foreignId('whatsapp_flow_id')->nullable()->constrained()->nullOnDelete();
            $t->string('date_field')->default('appointment_date');
            $t->string('time_field')->default('appointment_time');
            $t->string('name_field')->default('customer_name');
            $t->text('api_secret')->nullable();
            $t->timestamps();
        });
        Schema::create('appointments', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('booking_service_id')->constrained()->cascadeOnDelete();
            $t->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $t->string('customer_name');
            $t->string('phone');
            $t->string('status')->default('confirmed');
            $t->timestamp('starts_at');
            $t->timestamp('ends_at');
            $t->string('idempotency_key', 100);
            $t->string('source');
            $t->timestamps();
            $t->unique(['booking_service_id', 'idempotency_key']);
            $t->index(['booking_service_id', 'starts_at', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['operation_events', 'appointments', 'booking_services', 'ai_usage_records', 'ai_operations_settings', 'response_cycles', 'conversation_periods', 'workflow_runs', 'workflow_revisions'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('campaign_recipients', fn (Blueprint $t) => $t->dropColumn(['recovery_count', 'recovered_at', 'failure_kind']));
        Schema::table('api_connections', fn (Blueprint $t) => $t->dropColumn(['last_webhook_at', 'last_inbound_at', 'health_checked_at', 'health_details']));
    }
};
