<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: which templates each person last started a design from, for "Recently used" on the
 * Templates page. One row per person and template, moved to the top on each use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('design_template_id')->constrained()->cascadeOnDelete();
            $table->timestamp('used_at');
            $table->unique(['user_id', 'design_template_id']);
            $table->index(['user_id', 'used_at']);
            $table->index('design_template_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('design_template_uses');
    }
};
