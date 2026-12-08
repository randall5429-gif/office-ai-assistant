<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Saved forms (D-036): a government or other form with the fill plan staff approved. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();          // "PD 11", as staff call it
            $table->string('title');                    // the run title, e.g. "PD 11 2026"
            $table->json('forms');                      // [{file_name, template, plan, source_name}]
            $table->foreignId('form_run_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('used')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_templates');
    }
};
