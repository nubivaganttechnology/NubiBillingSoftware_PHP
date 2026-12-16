<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('business_subtype_masters', function (Blueprint $table) {
            $table->string('id', 255)->primary();
            $table->string('business_type_id', 255);
            $table->string('name', 255);
            $table->string('status', 100)->default('active')->index();
            $table->tinyInteger('is_deleted')->default(0)->index();
            $table->foreign('business_type_id')
                ->references('id')
                ->on('business_types')
                ->restrictOnDelete();
            $table->unique(['business_type_id', 'name'], 'business_subtype_type_name_unique');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_subtype_masters');
    }
};
