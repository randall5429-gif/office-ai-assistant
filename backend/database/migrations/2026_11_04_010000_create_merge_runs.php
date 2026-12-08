<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mail merges (D-038): letters written once with blanks, made for every row of a list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merge_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->json('templates');              // [{title, file_name, for_groups, blocks}]
            $table->json('rows');                   // [{ref, group, ...fields}]
            $table->string('status');               // prepared, running, done
            $table->json('results')->nullable();    // {documents: {ref: [ids]}}
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merge_runs');
    }
};
