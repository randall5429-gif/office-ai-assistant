<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ComSec's Personal Listing (Active): every current director, alternate director,
     * member and secretary of every company, one row per person per company (D-022).
     * Replaced as a whole by each read.
     */
    public function up(): void
    {
        Schema::create('company_people', function (Blueprint $table) {
            $table->id();
            // Matched by registration number; null if the company is not in `companies`.
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('company_name')->nullable();
            $table->string('company_no')->nullable();
            $table->string('new_registration_no')->nullable()->index();
            $table->string('name');
            $table->string('id_type')->nullable();
            $table->string('id_number')->nullable()->index();
            $table->string('nationality')->nullable();
            $table->string('lodge_by')->nullable();
            $table->boolean('is_director')->default(false);
            $table->boolean('is_alt_director')->default(false);
            $table->boolean('is_member')->default(false);
            $table->boolean('is_secretary')->default(false);
            $table->string('director_email')->nullable();
            $table->string('member_email')->nullable();
            $table->string('secretary_email')->nullable();
            // The whole row as read (every column, including the two "(H)" flags).
            $table->json('row');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_people');
    }
};
