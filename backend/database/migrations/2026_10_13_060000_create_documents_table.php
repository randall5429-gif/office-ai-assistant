<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drafts the assistant writes (plan §3.3): the content Claude wrote (`spec`), the
     * gaps it marked, and the rendered DOCX/PDF files. A revision is a new row.
     */
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('file_name');
            $table->json('spec');
            $table->json('unresolved');
            $table->unsignedInteger('pages')->default(0);
            $table->string('docx_path');
            $table->string('pdf_path');
            $table->timestamps();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->foreignId('document_id')->nullable()->after('body')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('document_id');
        });
        Schema::dropIfExists('documents');
    }
};
