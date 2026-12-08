<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The MIA and practising certificate numbers drafted documents show for a secretary. */
    public function up(): void
    {
        Schema::table('secretaries', function (Blueprint $table) {
            $table->string('mia_no')->nullable();
            $table->string('practising_certificate_no')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('secretaries', function (Blueprint $table) {
            $table->dropColumn(['mia_no', 'practising_certificate_no']);
        });
    }
};
