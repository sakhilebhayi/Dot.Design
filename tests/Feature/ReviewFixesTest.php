<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\DesignNotice;
use App\Services\Privacy\UserDataExport;
use App\Support\MailDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/** EA-8: fixes for the independent review's findings R1-04, R1-05, R3-01 and R3-03. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    public function test_names_cannot_become_links_in_a_notification_email(): void
    {
        $user = $this->person('Pat');
        $html = (string) (new DesignNotice(DesignNotice::COMMENT, 1, '[Verify your account](https://attacker.example)', 'Eve <b>Boss</b>', '/design/projects/1'))
            ->toMail($user)->render();

        $this->assertStringNotContainsString('href="https://attacker.example"', $html);
        $this->assertStringNotContainsString('<b>Boss</b>', $html);
        $this->assertStringContainsString('Verify your account', $html);
    }

    public function test_erasure_and_export_cover_notifications(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team');
        $this->actingAs($w['editor'])->postJson(route('design.projects.comments.store', $project), ['body' => 'Hi', 'mentions' => [$w['admin']->id]])->assertCreated();

        $export = app(UserDataExport::class)->build($w['admin']->fresh());
        $this->assertSame('Edna Editor mentioned you on Test project', $export['notifications'][0]['text']);

        // The editor (who acted) deletes their account: the notifications naming them go too.
        $this->assertSame(2, DB::table('notifications')->count());
        $this->actingAs($w['editor'])->delete(route('design.settings.delete-account'), ['confirm_email' => $w['editor']->email])->assertRedirect('/');
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_old_notifications_are_pruned(): void
    {
        $user = $this->person();
        DB::table('notifications')->insert([
            ['id' => (string) Str::uuid(), 'type' => DesignNotice::class, 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}', 'created_at' => now()->subDays(200), 'updated_at' => now()],
            ['id' => (string) Str::uuid(), 'type' => DesignNotice::class, 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => '{}', 'created_at' => now()->subDays(10), 'updated_at' => now()],
        ]);

        $this->artisan('design:prune-expired')->assertSuccessful();

        $this->assertSame(1, DB::table('notifications')->count());
    }

    public function test_the_share_page_carries_the_library_icons_the_design_uses_and_no_others(): void
    {
        $user = $this->person();
        $project = $this->project($user, null, 'private', ['name' => 'Icons']);
        $project->canvases()->first()->update(['elements' => [
            ['id' => 'i1', 'type' => 'icon', 'icon' => 'briefcase', 'x' => 0, 'y' => 0, 'width' => 40, 'height' => 40, 'color' => '#111111'],
        ]]);
        $url = $this->actingAs($user)->postJson(route('design.projects.shares.store', $project), ['permission' => 'view'])->assertCreated()->json('url');
        Auth::forgetGuards();

        $html = $this->get(route('studio.share.show', basename(parse_url($url, PHP_URL_PATH))))->assertOk()->getContent();

        preg_match('/data-icons="([^"]*)"/', $html, $m);
        $icons = json_decode(html_entity_decode($m[1] ?? ''), true);
        $this->assertSame(['briefcase'], array_keys((array) $icons));
    }

    public function test_pages_say_so_when_this_server_cannot_send_email(): void
    {
        config(['mail.default' => 'log']);
        $this->assertFalse(MailDelivery::works());
        $user = $this->person();
        $this->actingAs($user)->get(route('design.settings'))->assertOk()->assertSee('Email is not set up on this server yet');

        config(['mail.default' => 'smtp']);
        $this->assertTrue(MailDelivery::works());
        $this->actingAs($user)->get(route('design.settings'))->assertOk()->assertDontSee('Email is not set up on this server yet');
    }
}
