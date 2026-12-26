<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_notifications')) {
            return;
        }

        Schema::create('user_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->string('business_id', 100)->nullable()->index();
            $table->string('category', 40)->default('SYSTEM')->index();
            $table->string('type', 80)->default('general')->index();
            $table->string('title', 255);
            $table->text('body');
            $table->string('target_screen', 80)->nullable();
            $table->longText('data')->nullable();
            $table->string('dedupe_key', 160)->nullable()->index();
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'read_at', 'created_at'], 'user_notif_user_read_created_idx');
            $table->index(['user_id', 'dedupe_key', 'created_at'], 'user_notif_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
    }
};
