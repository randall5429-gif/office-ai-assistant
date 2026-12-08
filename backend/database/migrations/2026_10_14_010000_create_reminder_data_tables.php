<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Data for the automatic reminders (REMINDERS.md, D-021) and the dashboard:
     * companies from ComSec's Master Listing, the firm's secretaries, each read of the
     * listing, and the activity log of everything the AI PC does.
     */
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            // Key: the 12-digit registration number (always filled in the listing).
            $table->string('new_registration_no')->nullable()->unique();
            $table->string('registration_no')->nullable()->index();
            $table->string('ref_no')->nullable();
            $table->string('name');
            $table->string('year_end')->nullable();          // as listed, e.g. "Jun-2025"
            $table->date('incorporated_on')->nullable();
            $table->string('email')->nullable();
            $table->string('secretary_name')->nullable();
            $table->text('registered_address')->nullable();
            $table->string('tel')->nullable();
            $table->string('hp')->nullable();
            $table->boolean('in_listing')->default(true);    // in the latest Active listing
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->index('name');
        });

        Schema::create('secretaries', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();                // as in ComSec's Secretary Name
            $table->string('email')->nullable();
            $table->timestamps();
        });

        Schema::create('listing_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_job_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason');                        // schedule, catch-up, dashboard, command
            $table->string('status');                        // queued, succeeded, failed
            $table->unsignedInteger('record_count')->nullable();
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('removed')->default(0);
            $table->json('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at')->index();
            $table->string('kind')->index();                 // e.g. listing.sync, comsec.lookup
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject')->nullable();           // usually a company name
            $table->text('summary');
            $table->string('outcome')->default('ok');        // ok, warning, error
            $table->json('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activities');
        Schema::dropIfExists('listing_syncs');
        Schema::dropIfExists('secretaries');
        Schema::dropIfExists('companies');
    }
};
