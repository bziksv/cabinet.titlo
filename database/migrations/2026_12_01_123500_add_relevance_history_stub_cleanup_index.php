<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ускоряет чистку заглушек relevance_history (user_id+phrase+link+нули)
 * без касания longtext html_main_page.
 */
class AddRelevanceHistoryStubCleanupIndex extends Migration
{
    public function up()
    {
        Schema::table('relevance_history', function (Blueprint $table) {
            $table->index(
                ['user_id', 'phrase', 'main_link', 'position', 'points'],
                'relevance_history_stub_cleanup_idx'
            );
        });
    }

    public function down()
    {
        Schema::table('relevance_history', function (Blueprint $table) {
            $table->dropIndex('relevance_history_stub_cleanup_idx');
        });
    }
}
