<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WhatsApp (D-031): the staff numbers allowed to instruct the assistant, and on each chat
     * message its WhatsApp id (incoming: to ignore a webhook delivered twice) and how its
     * delivery went (outgoing).
     */
    public function up(): void
    {
        Schema::create('allowed_senders', function (Blueprint $table) {
            $table->id();
            // Digits with the country code, as WhatsApp gives it: 60123456789.
            $table->string('phone')->unique();
            $table->string('name');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('whatsapp_refusals', function (Blueprint $table) {
            $table->id();
            // A number not on the list, told once a day that it cannot use the assistant.
            $table->string('phone')->unique();
            $table->string('profile_name')->nullable();
            $table->unsignedInteger('messages')->default(0);
            $table->timestamp('told_at')->nullable();
            $table->timestamps();
        });

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('external_id')->nullable()->unique()->after('bundle_id');
            $table->string('delivery')->nullable()->after('external_id'); // sent, delivered, read, failed
            $table->text('delivery_error')->nullable()->after('delivery');
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
            $table->dropColumn(['external_id', 'delivery', 'delivery_error']);
        });
        Schema::dropIfExists('whatsapp_refusals');
        Schema::dropIfExists('allowed_senders');
    }
};
