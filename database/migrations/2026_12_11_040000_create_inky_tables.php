<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Inky's conversations, one per person per organization.
     *
     * Message text is stored as the model saw it, with customers as
     * "Customer 3". `aliases` is the key to that: it holds which customer each
     * number stands for, and it is the only place the two are joined.
     */
    public function up(): void
    {
        Schema::create('inky_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('teams')->cascadeOnDelete();
            $table->string('title', 120);
            $table->json('aliases')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'organization_id', 'updated_at']);
        });

        Schema::create('inky_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('inky_conversation_id')->constrained('inky_conversations')->cascadeOnDelete();
            $table->string('role', 12);
            $table->text('content');
            $table->json('figures')->nullable();
            $table->timestamps();

            $table->index(['inky_conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inky_messages');
        Schema::dropIfExists('inky_conversations');
    }
};
