<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

/** EA-4 F-02: the retired v1 endpoints are not registered unless DESIGN_LEGACY_V1_API says so (only phpunit does). */
class LegacyV1RoutesTest extends TestCase
{
    public function test_production_does_not_register_the_v1_endpoints(): void
    {
        $saved = [getenv('DESIGN_LEGACY_V1_API'), $_ENV['DESIGN_LEGACY_V1_API'] ?? null, $_SERVER['DESIGN_LEGACY_V1_API'] ?? null];
        putenv('DESIGN_LEGACY_V1_API');
        unset($_ENV['DESIGN_LEGACY_V1_API'], $_SERVER['DESIGN_LEGACY_V1_API']);
        Env::enablePutenv();

        try {
            $config = require config_path('design.php');
            $this->assertFalse($config['legacy_v1_api']);
        } finally {
            if ($saved[0] !== false) {
                putenv('DESIGN_LEGACY_V1_API='.$saved[0]);
            }
            if ($saved[1] !== null) {
                $_ENV['DESIGN_LEGACY_V1_API'] = $saved[1];
            }
            if ($saved[2] !== null) {
                $_SERVER['DESIGN_LEGACY_V1_API'] = $saved[2];
            }
        }
    }

    public function test_the_routes_file_only_registers_them_behind_the_flag(): void
    {
        $routes = (string) file_get_contents(base_path('routes/web.php'));
        $gate = strpos($routes, "if (config('design.legacy_v1_api'))");

        $this->assertNotFalse($gate);
        foreach (["'projects.canvases.store'", "'projects.canvases.update'", "'projects.canvases.export.svg'", "'projects.canvases.export.png'", "'projects.ai-generations.store'"] as $name) {
            $this->assertGreaterThan($gate, strpos($routes, $name), "$name must be inside the legacy gate");
        }
    }
}
