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
        Schema::table('readmission_requests', function (Blueprint $table) {
            $table->dropColumn('channel');
        });
    }

    /**
     * Restore the column with a default; previous channel values are not recoverable.
     */
    public function down(): void
    {
        Schema::table('readmission_requests', function (Blueprint $table) {
            $table->enum('channel', ['online', 'f2f'])->default('online');
        });
    }
};
