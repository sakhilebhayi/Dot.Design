<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A text column holds 64 KB on MariaDB and any length on SQLite. These have no limit of their own, so on MariaDB they become long ones. */
return new class extends Migration
{
    /** @var array<string, array<string, bool>> table => column => may be empty */
    private const LONG = [
        'token_sets' => ['description' => true],
        'design_tokens' => ['description' => true],
        'components' => ['description' => true],
    ];

    public function up(): void
    {
        $this->change('longText');
    }

    /** A text longer than 64 KB stops this rather than being cut. */
    public function down(): void
    {
        $this->change('text');
    }

    private function change(string $type): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach (self::LONG as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns, $type): void {
                foreach ($columns as $column => $nullable) {
                    $blueprint->{$type}($column)->nullable($nullable)->change();
                }
            });
        }
    }
};
