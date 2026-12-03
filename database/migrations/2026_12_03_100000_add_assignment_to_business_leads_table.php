<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The salesperson responsible for a researched business. `user_id` stays the person who found it
 * (researcher credit); `assigned_to` is who works it. Set by a manager/admin, or when the business
 * is saved to the CRM for someone else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_leads', function (Blueprint $table) {
            $table->foreignId('assigned_to')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->dateTime('assigned_at')->nullable()->after('assigned_to');
        });
    }

    public function down(): void
    {
        Schema::table('business_leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_to');
            $table->dropColumn('assigned_at');
        });
    }
};
