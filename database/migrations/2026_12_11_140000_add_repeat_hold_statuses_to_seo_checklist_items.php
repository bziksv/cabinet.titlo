<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRepeatHoldStatusesToSeoChecklistItems extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_checklist_items') || Schema::hasColumn('seo_checklist_items', 'repeat_hold_statuses')) {
            return;
        }

        Schema::table('seo_checklist_items', function (Blueprint $table) {
            $table->text('repeat_hold_statuses')->nullable()->after('repeat_rule');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('seo_checklist_items') || !Schema::hasColumn('seo_checklist_items', 'repeat_hold_statuses')) {
            return;
        }

        Schema::table('seo_checklist_items', function (Blueprint $table) {
            $table->dropColumn('repeat_hold_statuses');
        });
    }
}
