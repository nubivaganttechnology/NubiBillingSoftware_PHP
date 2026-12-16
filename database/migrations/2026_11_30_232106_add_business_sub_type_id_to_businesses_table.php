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
        if (! Schema::hasColumn('businesses', 'business_sub_type_id')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->string('business_sub_type_id', 255)->nullable()->index();
                $table->foreign('business_sub_type_id')
                    ->references('id')
                    ->on('business_subtype_masters')
                    ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('businesses', 'business_sub_type_id')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropForeign(['business_sub_type_id']);
                $table->dropColumn('business_sub_type_id');
            });
        }
    }
};
