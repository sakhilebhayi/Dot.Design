<?php

namespace Tests\Feature\Business;

use App\Models\DesignTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessFixtures;
use Tests\TestCase;

/**
 * Connected template library T5: "Recently used" on the Templates page. A design started from a template is remembered
 * per person; the page lists the last ones first, each once, through what the person can still see.
 */
class TemplateRecentlyUsedTest extends TestCase
{
    use BusinessFixtures;
    use RefreshDatabase;

    private function start(User $user, string $template): void
    {
        $this->actingAs($user)->postJson(route('design.projects.from-brief'), [
            'template' => $template,
            'brief' => ['goal' => 'announce_sale', 'business_name' => 'Thandi Bakery', 'what' => 'Pie week', 'details' => [], 'style' => 'bold'],
        ])->assertCreated();
    }

    /** @return array<string, mixed> */
    private function boot(User $user): array
    {
        $html = $this->actingAs($user)->get(route('design.templates.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="templates-boot">(.*?)</script>#s', (string) $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function recent(User $user): array
    {
        return array_column($this->boot($user)['recent'], 'slug');
    }

    public function test_a_design_started_from_a_template_shows_it_first_with_a_preview(): void
    {
        $this->seedFixtureTemplates();
        $user = $this->workspaceUser();
        $this->assertSame([], $this->recent($user));

        Carbon::setTestNow('2026-12-14 09:00:00');
        $this->start($user, 'fixture-sale-bold-square');
        Carbon::setTestNow('2026-12-14 09:05:00');
        $this->start($user, 'fixture-menu-clean-a4');
        $this->assertSame(['fixture-menu-clean-a4', 'fixture-sale-bold-square'], $this->recent($user));

        Carbon::setTestNow('2026-12-14 09:10:00');
        $this->start($user, 'fixture-sale-bold-square');
        $this->assertSame(['fixture-sale-bold-square', 'fixture-menu-clean-a4'], $this->recent($user));
        $this->assertSame(2, DB::table('design_template_uses')->where('user_id', $user->id)->count());

        $first = $this->boot($user)['recent'][0];
        $this->assertArrayHasKey('preview', $first);
        $this->assertNotSame([], $first['preview']['elements']);
        $this->assertSame(2, (int) DesignTemplate::withoutGlobalScopes()->where('slug', 'fixture-sale-bold-square')->value('uses'));
    }

    public function test_it_is_per_person_and_a_retired_template_drops_out(): void
    {
        $this->seedFixtureTemplates();
        $user = $this->workspaceUser();
        $other = $this->workspaceUser();
        $this->start($user, 'fixture-sale-bold-square');
        $this->start($user, 'fixture-menu-clean-a4');

        $this->assertSame([], $this->recent($other));

        DesignTemplate::withoutGlobalScopes()->where('slug', 'fixture-menu-clean-a4')->update(['status' => 'retired']);
        $this->assertSame(['fixture-sale-bold-square'], $this->recent($user));
    }

    public function test_a_dry_run_fill_is_not_a_use(): void
    {
        $this->seedFixtureTemplates();
        $user = $this->workspaceUser();
        $template = $this->fixtureTemplate();

        $this->actingAs($user)->postJson(route('design.templates.fill', $template->slug), [
            'brief' => ['goal' => 'announce_sale', 'business_name' => 'Thandi Bakery', 'details' => []],
        ])->assertOk();

        $this->assertSame([], $this->recent($user));
    }

    public function test_a_template_from_a_workspace_the_person_has_left_drops_out(): void
    {
        $this->seedFixtureTemplates();
        $owner = $this->workspaceUser();
        $member = $this->addMember($owner->currentTeam, User::factory()->withPersonalTeam()->create());
        $team = DesignTemplate::withoutGlobalScopes()->where('slug', 'fixture-sale-bold-square')->firstOrFail()->replicate();
        $team->forceFill(['slug' => 'team-sale', 'source' => 'team', 'team_id' => $owner->current_team_id, 'user_id' => $owner->id, 'uses' => 0])->save();

        $this->start($member, 'team-sale');
        $this->assertSame(['team-sale'], $this->recent($member));

        $owner->currentTeam->users()->detach($member);
        $member->switchTeam($member->personalTeam());
        $this->assertSame([], $this->recent($member->fresh()));
    }
}
