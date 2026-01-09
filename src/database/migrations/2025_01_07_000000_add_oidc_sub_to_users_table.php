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
            $oidcSubField = config('oidc-auth.oidc_sub_field', 'oidc_sub');
            
            // Only add column if it doesn't exist
            if (!Schema::hasColumn('users', $oidcSubField)) {
                $table->string($oidcSubField)->after('email')->nullable()->index();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $oidcSubField = config('oidc-auth.oidc_sub_field', 'oidc_sub');
            
            if (Schema::hasColumn('users', $oidcSubField)) {
                $table->dropColumn($oidcSubField);
            }
        });
    }
};