<?php

namespace Tests\Feature\Business;

use App\Models\BrandKit;
use App\Models\DesignAsset;
use App\Services\Design\BrandKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BusinessFixtures;
use Tests\TestCase;

/** Two people change brand kits at once: the second one loaded the kit before the first one changed it. */
class BrandKitTurnsTest extends TestCase
{
    use BusinessFixtures;
    use RefreshDatabase;

    public function test_a_kit_that_stopped_being_the_default_can_be_made_the_default_again(): void
    {
        $user = $this->workspaceUser();
        $this->actingAs($user);
        $kits = app(BrandKitService::class);
        $first = $kits->create($user, ['name' => 'First']);
        $second = $kits->create($user, ['name' => 'Second']);
        $loadedEarlier = BrandKit::findOrFail($first->id);

        $kits->makeDefault($second);
        $kits->makeDefault($loadedEarlier);

        $this->assertSame([$first->id], BrandKit::where('is_default', true)->pluck('id')->all());
    }

    public function test_deleting_a_kit_that_stopped_being_the_default_leaves_one_default(): void
    {
        $user = $this->workspaceUser();
        $this->actingAs($user);
        $kits = app(BrandKitService::class);
        $first = $kits->create($user, ['name' => 'First']);
        $kits->create($user, ['name' => 'Second']);
        $third = $kits->create($user, ['name' => 'Third']);
        $loadedEarlier = BrandKit::findOrFail($first->id);

        $kits->makeDefault($third);
        $kits->delete($loadedEarlier, $user);

        $this->assertSame([$third->id], BrandKit::where('is_default', true)->pluck('id')->all());
        $this->assertNull(BrandKit::find($first->id));
    }

    public function test_every_picture_put_in_a_kit_gives_it_a_new_version(): void
    {
        $user = $this->workspaceUser();
        $this->actingAs($user);
        $kits = app(BrandKitService::class);
        $kit = $kits->create($user, ['name' => 'First']);
        $loadedEarlier = BrandKit::findOrFail($kit->id);
        $pictures = array_map(fn (int $i): int => DesignAsset::forceCreate(['user_id' => $user->id, 'team_id' => $user->current_team_id, 'name' => "p$i", 'type' => 'image', 'file_path' => "p/$i.png", 'mime_type' => 'image/png', 'file_size' => 10, 'width' => 5, 'height' => 5])->id, [1, 2]);

        $kits->attachAsset($kit, $user, $pictures[0], 'image');
        $kits->attachAsset($loadedEarlier, $user, $pictures[1], 'image');

        $this->assertSame(3, BrandKit::findOrFail($kit->id)->version);
    }
}
