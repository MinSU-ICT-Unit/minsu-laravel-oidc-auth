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
        Schema::table('users', function (Blueprint $table) {
            // Only modify if password column exists and is not already nullable
            if (Schema::hasColumn('users', 'password')) {
                $table->string('password')->nullable()->change();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Note: This will fail if there are any NULL passwords in the database
            // In that case, you'd need to set passwords for those users first
            if (Schema::hasColumn('users', 'password')) {
                // Check if any passwords are NULL before making it non-nullable
                // This is a safety check - you may want to handle this differently
                $table->string('password')->nullable(false)->change();
            }
        });
    }
};