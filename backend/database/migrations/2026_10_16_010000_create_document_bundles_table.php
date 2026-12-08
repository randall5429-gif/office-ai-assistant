<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The documents drafted for one request, sent as one chat message: all PDFs in one file
     * to check and print, and all Word files in one zip.
     */
    public function up(): void
    {
        Schema::create('document_bundles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('file_name');
            $table->unsignedInteger('pages')->default(0);
            $table->string('pdf_path');
            $table->string('zip_path');
            $table->timestamps();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('bundle_id')->nullable()->after('conversation_id')->constrained('document_bundles')->nullOnDelete();
        });
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->foreignId('bundle_id')->nullable()->after('document_id')->constrained('document_bundles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bundle_id');
        });
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bundle_id');
        });
        Schema::dropIfExists('document_bundles');
    }
};
