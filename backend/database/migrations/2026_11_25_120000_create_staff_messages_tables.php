<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('staff_messages')) {
            Schema::create('staff_messages', function (Blueprint $table) {
                $table->id();
                $table->string('subject', 180)->nullable();
                $table->text('body');
                $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                $table->index(['created_by', 'created_at']);
            });
        }

        if (! Schema::hasTable('staff_message_recipients')) {
            Schema::create('staff_message_recipients', function (Blueprint $table) {
                $table->id();
                $table->foreignId('staff_message_id')->constrained('staff_messages')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamp('seen_at')->nullable();
                $table->timestamps();

                $table->unique(['staff_message_id', 'user_id']);
                $table->index(['user_id', 'seen_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_message_recipients');
        Schema::dropIfExists('staff_messages');
    }
};
