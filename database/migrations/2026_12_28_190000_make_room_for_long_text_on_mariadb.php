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
        $this->pages(1300); // sixty page numbers of any size, with commas
    }

    /** A text longer than 64 KB stops this rather than being cut. */
    public function down(): void
    {
        $this->pages(255);
        $this->change('text');
    }

    /** SQLite does not hold a value to its column's length; the others do. */
    private function pages(int $length): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('design_exports', function (Blueprint $blueprint) use ($length): void {
                $blueprint->string('pages', $length)->default('all')->change();
            });
        }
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
