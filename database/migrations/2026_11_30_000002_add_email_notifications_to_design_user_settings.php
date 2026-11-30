<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** EA-3 E-02: a person can turn off the email copy of their notifications (on by default; the in-app list always fills). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('design_user_settings', 'email_notifications')) {
            Schema::table('design_user_settings', function (Blueprint $table) {
                $table->boolean('email_notifications')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('design_user_settings', 'email_notifications')) {
            Schema::table('design_user_settings', function (Blueprint $table) {
                $table->dropColumn('email_notifications');
            });
        }
    }
};
