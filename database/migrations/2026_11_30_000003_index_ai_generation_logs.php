<?php

use App\Support\Db\IndexDropper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EA-4 P-05: the image-request log is read by person (data export, account erasure) and by age (the retention prune),
 * and had no index for either (a foreign key does not index on SQLite or PostgreSQL). Additive. design_projects.template_id
 * is not indexed on purpose: nothing filters by it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_generation_logs', function (Blueprint $table) {
            if (! Schema::hasIndex('ai_generation_logs', 'ai_generation_logs_user_id_index')) {
                $table->index('user_id');
            }
            if (! Schema::hasIndex('ai_generation_logs', 'ai_generation_logs_created_at_index')) {
                $table->index('created_at');
            }
        });
    }

    public function down(): void
    {
        IndexDropper::dropKeepingForeignKeys('ai_generation_logs', 'ai_generation_logs_user_id_index');
        Schema::table('ai_generation_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });
    }
};
