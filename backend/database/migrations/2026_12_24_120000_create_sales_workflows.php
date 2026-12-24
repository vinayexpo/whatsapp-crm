<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', fn (Blueprint $table) => $table->json('sales_settings')->nullable());
        Schema::table('contacts', fn (Blueprint $table) => $table->json('sales_requirements')->nullable());
        Schema::create('sales_quotes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('reference', 24)->unique();
            $table->string('title', 120);
            $table->text('terms');
            $table->unsignedBigInteger('total');
            $table->unsignedBigInteger('requested_amount');
            $table->string('status', 24)->default('draft');
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->string('payment_link_id')->nullable()->unique();
            $table->text('payment_url')->nullable();
            $table->timestamp('payment_sent_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
        Schema::create('sales_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_quote_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('source_key', 80)->unique();
            $table->string('status', 24)->default('pending');
            $table->timestamp('due_at');
            $table->unsignedBigInteger('after_message_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_reminders');
        Schema::dropIfExists('sales_quotes');
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('sales_requirements'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('sales_settings'));
    }
};
