<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The company's whole Master Listing row, every column as read (keep
     * what is not used yet too). The columns the reminders use stay in their own fields.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->json('listing_row')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('listing_row');
        });
    }
};
