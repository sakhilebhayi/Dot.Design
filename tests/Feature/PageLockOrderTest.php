<?php

namespace Tests\Feature;

use App\Services\Design\PageStore;
use App\Services\Design\VersionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\KnowsTheDatabase;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/** Everything that changes a design's pages takes the project first and then the pages, so two people never each hold what the other waits for. */
class PageLockOrderTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;
    use StudioWorld;

    public function test_every_change_to_a_page_takes_the_project_first(): void
    {
        $user = $this->person();
        $project = $this->project($user);
        $page = $project->canvases()->firstOrFail();
        $pages = app(PageStore::class);
        $version = app(VersionService::class)->snapshot($project, 'manual', $user);

        $this->assertProjectFirst('a save', fn () => $this->assertTrue($pages->save($project, $page, $user, ['revision' => 1, 'elements' => [$this->textElement()]])->saved));
        $this->assertProjectFirst('a new page', fn () => $pages->add($project, $user, ['elements' => []], $page->id, null));
        $this->assertProjectFirst('a new order', fn () => $pages->reorder($project, $project->canvases()->pluck('id')->reverse()->map(fn ($id) => (int) $id)->values()->all(), $user));
        $this->assertProjectFirst('a copy of a page', fn () => $pages->duplicate($project, $page->fresh(), $user));
        $this->assertProjectFirst('a deleted page', fn () => $pages->delete($project, $project->canvases()->orderByDesc('id')->firstOrFail(), $user));
        $this->assertProjectFirst('a version put back', fn () => app(VersionService::class)->restore($version, $user));
    }

    private function assertProjectFirst(string $what, callable $change): void
    {
        $outside = DB::transactionLevel();
        $first = null;
        DB::listen(function (QueryExecuted $query) use ($outside, &$first): void {
            if ($first === null && DB::transactionLevel() > $outside && ! str_contains(strtolower($query->sql), 'savepoint')) {
                $first = self::plainSql($query->sql);
            }
        });
        $change();
        $this->assertStringContainsString('from "design_projects"', (string) $first, $what);
    }
}
