<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_bxdomains_clouds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('name_id')->unique()->constrained('ext_bxdomains_names')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('token');
            $table->string('zone', 64);
            $table->string('state', 20);
            $table->json('hosts');
            $table->json('before')->nullable();
            $table->unsignedSmallInteger('left')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_bxdomains_clouds');
    }
};
