<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->foreignId('api_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['campaign_id', 'api_connection_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropIndex(['campaign_id', 'api_connection_id']);
            $table->dropConstrainedForeignId('api_connection_id');
        });
    }
};
