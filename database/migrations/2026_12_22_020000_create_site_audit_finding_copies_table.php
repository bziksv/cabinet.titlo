<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Персональные названия и подсказки к кодам отчётов Site Audit (на user_id).
 */
class CreateSiteAuditFindingCopiesTable extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_audit_finding_copies')) {
            return;
        }

        Schema::create('site_audit_finding_copies', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->index();
            $table->string('code', 64);
            $table->string('title', 255)->nullable();
            $table->text('help')->nullable();
            $table->text('client_help')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'code'], 'site_audit_finding_copies_user_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_audit_finding_copies');
    }
}
