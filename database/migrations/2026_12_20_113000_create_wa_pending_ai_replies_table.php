<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_pending_ai_replies', function (Blueprint $table) {
            $table->id();
            $table->string('sender_phone', 40)->nullable()->index();
            $table->string('sender_lid', 80)->nullable()->index();
            $table->string('clean_phone', 40)->index();
            $table->string('sender_name', 150)->nullable();
            $table->text('message');
            $table->string('message_id', 120)->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->timestamp('received_at');
            $table->timestamp('reply_due_at')->index();
            $table->timestamp('processed_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_pending_ai_replies');
    }
};
