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
        Schema::table('paid_ad_campaigns', function (Blueprint $table) {
            Schema::table('paid_ad_campaigns', fn (Blueprint $table) => $table->json('automation')->nullable());
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('paid_ad_campaigns', function (Blueprint $table) {
            Schema::table('paid_ad_campaigns', fn (Blueprint $table) => $table->dropColumn('automation'));
        });
    }
};
