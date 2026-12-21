<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['chatbots', 'chat_menu_flows'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->json('preview_cases')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['chatbots', 'chat_menu_flows'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('preview_cases'));
        }
    }
};
