<?php

namespace Tests\Feature;

use App\Models\DesignCanvas;
use App\Models\DesignShare;
use App\Services\CanvasSvgExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/** EA-4 P-02: a shared page is drawn once per revision, and a cached drawing never turns typed text into a URL. */
class ShareRenderCacheTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    private function shared(string $text): array
    {
        $user = $this->person();
        $project = $this->project($user, null, 'private', ['name' => 'Poster']);
        $project->canvases()->first()->update(['elements' => [$this->textElement('t', $text)]]);
        $url = $this->actingAs($user)->postJson(route('design.projects.shares.store', $project), ['permission' => 'view'])->assertCreated()->json('url');
        Auth::forgetGuards();

        return [$project, basename(parse_url($url, PHP_URL_PATH))];
    }

    public function test_the_page_is_drawn_once_until_it_changes(): void
    {
        [$project, $token] = $this->shared('First words');
        $calls = 0;
        $real = app(CanvasSvgExporter::class);
        $this->app->instance(CanvasSvgExporter::class, new class($real, $calls) extends CanvasSvgExporter
        {
            public function __construct(private CanvasSvgExporter $inner, private int &$count) {}

            public function export(DesignCanvas $canvas, ?\Closure $imageUrl = null): string
            {
                $this->count++;

                return $this->inner->export($canvas, $imageUrl);
            }
        });

        $this->get(route('studio.share.show', $token))->assertOk()->assertSee('First words');
        $this->get(route('studio.share.show', $token))->assertOk()->assertSee('First words');
        $this->assertSame(1, $calls, 'the second visit uses the cached drawing');

        $page = $project->canvases()->first();
        $page->update(['elements' => [$this->textElement('t', 'Second words')], 'revision' => $page->revision + 1]);
        $this->get(route('studio.share.show', $token))->assertOk()->assertSee('Second words')->assertDontSee('First words');
        $this->assertSame(2, $calls);
    }

    public function test_text_that_looks_like_a_placeholder_stays_text(): void
    {
        [, $token] = $this->shared('@@dd0000000000000000:1@@ and @@ddasset:1@@');

        $this->get(route('studio.share.show', $token))->assertOk()->assertSee('@@dd0000000000000000:1@@', false);
        $this->assertSame(1, DesignShare::count());
    }
}
