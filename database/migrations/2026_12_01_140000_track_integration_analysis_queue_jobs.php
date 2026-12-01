<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class TrackIntegrationAnalysisQueueJobs extends Migration
{
    public function up()
    {
        Schema::table('integration_analyses', function (Blueprint $table) {
            $table->unsignedBigInteger('queue_job_id')->nullable();
            $table->string('queue_dispatch_token', 36)->nullable();
            $table->string('queue_stage', 16)->nullable();
            $table->timestamp('queue_enqueued_at')->nullable();
            // Non-null sentinel makes least-recently-examined ordering indexable.
            $table->timestamp('queue_checked_at')->default('2000-01-01 00:00:00');
            $table->index(['status', 'queue_checked_at', 'id'], 'integration_queue_recovery_idx');
            $table->index(['status', 'queue_job_id'], 'integration_queue_legacy_idx');
        });
    }

    public function down()
    {
        Schema::table('integration_analyses', function (Blueprint $table) {
            $table->dropIndex('integration_queue_recovery_idx');
            $table->dropIndex('integration_queue_legacy_idx');
            $table->dropColumn(['queue_job_id', 'queue_dispatch_token', 'queue_stage', 'queue_enqueued_at', 'queue_checked_at']);
        });
    }
}
