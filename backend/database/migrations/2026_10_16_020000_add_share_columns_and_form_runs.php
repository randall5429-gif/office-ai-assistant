<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Master Listing's "Type Of Shares" (e.g. Ordinary) and "Details Of Shares" (Cash,
     * Cash/ Otherwise) as their own columns, to choose companies by them,
     * and the runs that fill a form in for many companies.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('type_of_shares')->nullable()->after('hp');
            $table->string('details_of_shares')->nullable()->after('type_of_shares');
        });
        // From the whole rows already kept, so the next read does not report every company changed.
        foreach (DB::table('companies')->whereNotNull('listing_row')->get(['id', 'listing_row']) as $company) {
            $row = json_decode($company->listing_row, true) ?: [];
            $value = fn (string $column) => trim((string) ($row[$column] ?? '')) ?: null;
            DB::table('companies')->where('id', $company->id)
                ->update(['type_of_shares' => $value('Type Of Shares'), 'details_of_shares' => $value('Details Of Shares')]);
        }

        Schema::create('form_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            // [{attachment_id, name, template, plan}]
            $table->json('forms');
            $table->json('company_ids');
            $table->json('filters')->nullable();
            $table->string('status')->default('running');
            // company id => {documents: [ids], gaps: [..]} or {skipped: reason}
            $table->json('results')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_runs');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['type_of_shares', 'details_of_shares']);
        });
    }
};
