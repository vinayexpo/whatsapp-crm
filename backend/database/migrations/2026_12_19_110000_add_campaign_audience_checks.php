<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', fn (Blueprint $table) => $table->json('audience_checks')->nullable());
        Schema::table('campaign_recipients', fn (Blueprint $table) => $table->unsignedBigInteger('selected_template_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn('selected_template_id'));
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('audience_checks'));
    }
};
