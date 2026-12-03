<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts an admin creates by hand (demo or test users, or customers set up over the phone): who made
 * them, and whether the person must replace the temporary password the first time they sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('created_by_admin_id')->nullable()->after('current_device_token')->constrained('users')->nullOnDelete();
            $table->boolean('must_change_password')->default(false)->after('created_by_admin_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_admin_id');
            $table->dropColumn('must_change_password');
        });
    }
};
