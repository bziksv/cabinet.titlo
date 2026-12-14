<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddTitleToProjectDescriptionTable extends Migration
{
    public function up()
    {
        Schema::table('project_description', function (Blueprint $table) {
            $table->string('title', 255)->nullable()->after('project_id');
        });
    }

    public function down()
    {
        Schema::table('project_description', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
}
