<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Automatic reminders (REMINDERS.md, D-021): one row per company × type × due date,
     * and one row per email sent for it (each sent at most once). Settings hold the
     * on/off switch and the go-live date.
     */
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::create('reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('type');                     // fs | arbo
            $table->date('due_on');
            // scheduled → (collecting) → sending → sent | done | review | skipped
            $table->string('status')->default('scheduled');
            $table->foreignId('worker_job_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'type', 'due_on']);
            $table->index(['status', 'due_on']);
        });

        Schema::create('reminder_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reminder_id')->constrained()->cascadeOnDelete();
            $table->string('kind');                     // letters | notice (to the secretary)
            $table->string('to_email');
            $table->string('to_name')->nullable();
            $table->json('roles')->nullable();          // company, director, member
            $table->json('cc')->nullable();
            $table->string('subject');
            $table->json('letters');                    // what to attach: [{type, member?}]
            $table->text('body')->nullable();
            // pending → sending → sent | review | failed
            $table->string('status')->default('pending');
            $table->json('sent_as')->nullable();        // actual To/CC (test mode: the test address)
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_messages');
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('settings');
    }
};
