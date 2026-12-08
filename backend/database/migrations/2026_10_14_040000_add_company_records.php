<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The stored copy of each company's ComSec record (D-022): company info, address,
     * directors, secretaries and members, read at 9 am and 5 pm. Worker jobs get a
     * background flag (scan reads wait behind everything else) and the company they read.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->json('comsec_record')->nullable();
            $table->timestamp('record_read_at')->nullable();
        });
        Schema::table('worker_jobs', function (Blueprint $table) {
            $table->boolean('background')->default(false);
            $table->foreignId('company_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('worker_jobs', function (Blueprint $table) {
            $table->dropIndex(['company_id']);
            $table->dropColumn(['background', 'company_id']);
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['comsec_record', 'record_read_at']);
        });
    }
};
