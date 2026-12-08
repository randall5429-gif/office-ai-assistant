<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Letters sent to clients: what went to which company on which date, and when it was settled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sent_letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('company_name');             // as on the documents, kept if the company is not the office's
            $table->string('matter');                   // the set, e.g. "Closure of bank account"
            $table->json('documents');                  // the titles of the documents in the set
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->date('sent_on');                    // office date
            $table->date('done_on')->nullable();
            $table->string('done_via')->nullable();     // "chat" or "dashboard"
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['done_on', 'sent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sent_letters');
    }
};
