<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Test reminders ("Send test now" on the dashboard): the real process for one company,
     * sent only to the test address, kept apart from the company's real reminders.
     */
    public function up(): void
    {
        Schema::table('reminders', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('type');
            $table->dropUnique(['company_id', 'type', 'due_on']);
        });
        Schema::table('reminders', function (Blueprint $table) {
            $table->unique(['company_id', 'type', 'due_on', 'is_test']);
        });
    }

    public function down(): void
    {
        Schema::table('reminders', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'type', 'due_on', 'is_test']);
        });
        Schema::table('reminders', function (Blueprint $table) {
            $table->dropColumn('is_test');
            $table->unique(['company_id', 'type', 'due_on']);
        });
    }
};
