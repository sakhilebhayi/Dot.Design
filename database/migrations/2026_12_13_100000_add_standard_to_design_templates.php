<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The template standard (connected template library T1) on curated templates: owner, review dates, jurisdiction, QA
 * status, the InfoDot processes and journey stages a template serves, an optional notice and the sample-data flag.
 * Status and version stay in their own columns. Saved team and personal templates leave it empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_templates', function (Blueprint $table) {
            $table->json('standard')->nullable()->after('content_hash');
        });
    }

    public function down(): void
    {
        Schema::table('design_templates', function (Blueprint $table) {
            $table->dropColumn('standard');
        });
    }
};
