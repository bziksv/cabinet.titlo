<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRelevanceQueuePriorityToIntegrationApiKeys extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('integration_api_keys', 'relevance_queue')) {
            Schema::table('integration_api_keys', function (Blueprint $table) {
                $table->string('relevance_queue', 40)->default('relevance_normal_priority');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('integration_api_keys', 'relevance_queue')) {
            Schema::table('integration_api_keys', function (Blueprint $table) {
                $table->dropColumn('relevance_queue');
            });
        }
    }
}
