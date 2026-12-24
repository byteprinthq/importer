<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impo_machines', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('machine');
            $table->string('key');
            $table->timestamps();
            $table->unique(['user_id', 'machine']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('impo_places', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('name', 80);
            // Holds passwords, encrypted.
            $table->longText('source');
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::create('impo_imports', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name')->default('');
            $table->foreignId('place_id')->nullable()->constrained('impo_places')->nullOnDelete();
            $table->string('kind', 10);
            $table->string('label');
            $table->string('status', 10);
            $table->string('step', 10);
            $table->boolean('trial')->default(false);
            // Encrypted. Without passwords as soon as they are not needed any more.
            $table->longText('source');
            // What the other panel said about its server, encrypted.
            $table->longText('old')->nullable();
            $table->longText('plan');
            $table->longText('state');
            $table->text('problem')->nullable();
            $table->boolean('stop')->default(false);
            $table->unsignedInteger('turn')->default(0);
            $table->timestamp('busy_at')->nullable();
            $table->timestamp('wake_at')->nullable();
            $table->timestamp('forget_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['server_id', 'status']);
            $table->index('status');
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impo_imports');
        Schema::dropIfExists('impo_places');
        Schema::dropIfExists('impo_machines');
    }
};
