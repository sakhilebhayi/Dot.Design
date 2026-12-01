<?php

namespace Tests\Feature;

use App\Models\DesignAsset;
use App\Models\DesignCanvas;
use App\Models\DesignProject;
use App\Models\DesignVersion;
use App\Models\User;
use App\Services\Design\ProjectAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/**
 * EA-8 (independent review R2-02, R2-03, R2-04): a page never ends up pointing at a picture that no longer exists, and
 * deleting a page leaves a version to get it back from.
 */
class AssetIntegrityTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    private function img(int $assetId): array
    {
        return ['id' => 'i', 'type' => 'image', 'x' => 0, 'y' => 0, 'width' => 50, 'height' => 50, 'asset_id' => $assetId, 'fit' => 'cover'];
    }

    private function asset(User $user, string $name): DesignAsset
    {
        $this->actingAs($user);

        return DesignAsset::create(['user_id' => $user->id, 'name' => $name, 'type' => 'image', 'file_path' => 'https://example.test/'.$name]);
    }

    public function test_restoring_a_version_turns_a_since_deleted_picture_into_an_empty_slot(): void
    {
        $user = $this->person();
        $project = $this->project($user);
        $page = $project->canvases()->first();
        $asset = $this->asset($user, 'a.png');

        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $page]), ['revision' => 1, 'elements' => [$this->img($asset->id)]])->assertOk();
        $version = $this->actingAs($user)->postJson(route('design.projects.versions.store', $project), ['label' => 'with picture'])->json('version.id');
        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $page]), ['revision' => 2, 'elements' => []])->assertOk();
        $this->actingAs($user)->deleteJson(route('design.assets.destroy', $asset))->assertOk();

        $this->actingAs($user)->postJson(route('design.projects.versions.restore', [$project, $version]))->assertOk();

        $element = DesignCanvas::find($page->id)->elements[0];
        $this->assertSame('image', $element['type']);
        $this->assertNull($element['asset_id'], 'the restored element is an empty picture slot, not a dangling reference');

        // And the old id cannot be put back by a save either ("already placed" only counts pictures that exist).
        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $page]), [
            'revision' => DesignCanvas::find($page->id)->revision, 'elements' => [$this->img($asset->id)],
        ])->assertStatus(422);
    }

    public function test_a_save_validated_before_a_delete_is_refused_when_it_commits_after_it(): void
    {
        $user = $this->person();
        $project = $this->project($user);
        $page = $project->canvases()->first();
        $asset = $this->asset($user, 'b.png');

        // The other request: the picture is deleted after this save checked it and before the save's transaction.
        $this->app->instance(ProjectAssets::class, new class(app(ProjectAssets::class)) extends ProjectAssets
        {
            public function __construct(private ProjectAssets $inner) {}

            public function allowedForSave(User $user, DesignProject $project, array $ids): array
            {
                $ok = $this->inner->allowedForSave($user, $project, $ids);
                DesignAsset::withoutGlobalScopes()->whereIn('id', $ids)->get()->each(fn (DesignAsset $a) => $a->deleteUnlessPlacedSince(now()->subSecond()));

                return $ok;
            }

            public function idsOn(array $elements, mixed $background = null): array
            {
                return $this->inner->idsOn($elements, $background);
            }
        });

        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $page]), ['revision' => 1, 'elements' => [$this->img($asset->id)]])
            ->assertStatus(422);

        $this->assertNull(DesignAsset::withoutGlobalScopes()->find($asset->id));
        $this->assertSame([], (array) DesignCanvas::find($page->id)->elements, 'nothing points at the deleted picture');
    }

    public function test_a_delete_after_a_recent_save_that_placed_the_picture_is_refused(): void
    {
        $user = $this->person();
        $project = $this->project($user);
        $page = $project->canvases()->first();
        $asset = $this->asset($user, 'c.png');
        $scanStarted = now()->subSecond();

        // The save lands between the full usage scan (which found nothing) and the delete.
        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $page]), ['revision' => 1, 'elements' => [$this->img($asset->id)]])->assertOk();

        $this->assertFalse($asset->deleteUnlessPlacedSince($scanStarted));
        $this->assertNotNull(DesignAsset::withoutGlobalScopes()->find($asset->id));
    }

    public function test_deleting_a_page_keeps_its_latest_content_in_a_version(): void
    {
        $user = $this->person();
        $project = $this->project($user);
        $second = $project->addPage(['name' => 'Second']);
        $this->actingAs($user)->putJson(route('design.projects.pages.update', [$project, $second]), ['revision' => 1, 'elements' => [$this->textElement('t', 'Precious work')]])->assertOk();

        $this->actingAs($user)->deleteJson(route('design.projects.pages.destroy', [$project, $second]))->assertOk();

        $kept = DesignVersion::where('design_project_id', $project->id)->get()->first(fn ($v) => str_contains((string) json_encode($v->pages), 'Precious work'));
        $this->assertNotNull($kept, 'a checkpoint holds the deleted page');
        $this->assertStringStartsWith('Before deleting page 2', (string) $kept->label);
    }
}
