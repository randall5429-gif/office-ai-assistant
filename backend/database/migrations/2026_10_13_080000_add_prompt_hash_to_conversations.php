<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which model, system prompt and tools the conversation's thinking blocks were made
     * with (see Assistant::alignPrefix).
     */
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('prompt_hash', 64)->nullable()->after('transcript');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('prompt_hash');
        });
    }
};
