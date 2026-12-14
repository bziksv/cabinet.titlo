<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddFreqPhraseToWordstatPhrases extends Migration
{
    public function up()
    {
        Schema::table('wordstat_phrases', function (Blueprint $table) {
            $table->unsignedBigInteger('freq_phrase')->nullable()->after('freq');
        });
    }

    public function down()
    {
        Schema::table('wordstat_phrases', function (Blueprint $table) {
            $table->dropColumn('freq_phrase');
        });
    }
}
