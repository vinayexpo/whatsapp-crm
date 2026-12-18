<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->json('productivity_settings')->nullable());
        Schema::create('saved_replies', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('title', 160);
            $t->string('shortcut', 40);
            $t->text('body');
            $t->timestamps();
            $t->unique(['company_id', 'shortcut']);
        });
        Schema::create('follow_up_tasks', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('title', 200);
            $t->text('notes')->nullable();
            $t->timestamp('due_at');
            $t->string('status')->default('open');
            $t->timestamp('notified_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'owner_id', 'status', 'due_at']);
        });
        Schema::create('customer_surveys', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $t->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status')->default('queued');
            $t->unsignedTinyInteger('score')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
            $t->index(['conversation_id', 'created_at']);
        });
        Schema::create('conversation_summaries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('conversation_id')->unique()->constrained()->cascadeOnDelete();
            $t->text('summary');
            $t->unsignedBigInteger('last_message_id');
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('customer_segments', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name', 160);
            $t->json('rules');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::table('campaigns', function (Blueprint $t) {
            $t->foreignId('customer_segment_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('booking_services', function (Blueprint $t) {
            $t->boolean('reminders_enabled')->default(false);
            $t->unsignedSmallInteger('reminder_hours')->default(24);
            $t->foreignId('reminder_template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
        });
        Schema::table('appointments', function (Blueprint $t) {
            $t->text('manage_token')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('reminder_consented_at')->nullable();
            $t->timestamp('reminder_queued_at')->nullable();
            $t->foreignId('reminder_recipient_id')->nullable()->constrained('campaign_recipients')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reminder_recipient_id');
            $t->dropColumn(['manage_token', 'confirmed_at', 'reminder_consented_at', 'reminder_queued_at']);
        });
        Schema::table('booking_services', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reminder_template_id');
            $t->dropColumn(['reminders_enabled', 'reminder_hours']);
        });
        Schema::table('campaigns', function (Blueprint $t) {
            $t->dropConstrainedForeignId('appointment_id');
            $t->dropConstrainedForeignId('customer_segment_id');
        });
        foreach (['customer_segments', 'conversation_summaries', 'customer_surveys', 'follow_up_tasks', 'saved_replies'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('productivity_settings'));
    }
};
