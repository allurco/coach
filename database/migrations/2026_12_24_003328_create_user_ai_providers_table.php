<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_ai_providers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('secure_credential_id')
                ->nullable()
                ->constrained('secure_credentials')
                ->nullOnDelete();
            $table->string('label', 80);
            $table->string('driver', 40);
            $table->string('base_url', 255)->nullable();
            $table->string('interactive_model', 120);
            $table->string('background_model', 120);
            $table->unsignedSmallInteger('priority')->default(10);
            $table->boolean('is_enabled')->default(true);
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_enabled', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_ai_providers');
    }
};
