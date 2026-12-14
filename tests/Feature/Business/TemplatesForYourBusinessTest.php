<?php

namespace Tests\Feature\Business;

use App\Models\DesignTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\Design\TemplateImporter;
use App\Services\Design\TemplateRepository;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BusinessFixtures;
use Tests\TestCase;

/**
 * Connected template library T5, owner decisions 13 and 14 December 2026: every curated template carries Start, Manage or
 * Grow, and the Templates page leads with the templates for the business's InfoDot journey stage, with the reason.
 */
class TemplatesForYourBusinessTest extends TestCase
{
    use BusinessFixtures;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private User $user;

    /** @var array<string, mixed>|null */
    private ?array $journey = ['stage' => 'start', 'stage_name' => 'Start', 'level' => 2, 'level_name' => 'Setting up'];

    private bool $allowed = true;

    private bool $unreachable = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'design', 'dotconnect.hub' => 'https://hub.test']);

        $importer = app(TemplateImporter::class);
        $read = $importer->read(base_path('database/templates'));
        $this->assertSame([], $read['refused']);
        $importer->import($read['valid']);

        $this->user = $this->workspaceUser(['infodot_user_uuid' => self::PERSON]);
        $acme = Team::factory()->create(['name' => 'Acme (Pty) Ltd', 'personal_team' => false, 'user_id' => $this->user->id]);
        $acme->forceFill(['infodot_team_uuid' => self::ACME])->save();
        $acme->users()->attach($this->user, ['role' => 'admin']);
        $this->user->switchTeam($acme);
        $this->user = $this->user->fresh();

        $this->mock(PersonContext::class, function ($mock) {
            $entry = fn () => ['uuid' => self::ACME, 'name' => 'Acme (Pty) Ltd', 'role' => 'owner',
                'access' => ['allowed' => $this->allowed, 'reason' => $this->allowed ? null : 'not_activated'],
                ...($this->allowed ? ['profile' => ['trading_name' => 'Acme Trading', ...($this->journey === null ? [] : ['journey' => $this->journey])]] : [])];
            $answer = function (string $person) use ($entry) {
                if ($this->unreachable) {
                    throw new ConnectUnavailable('unreachable', 'InfoDot could not be reached.');
                }

                return $person === self::PERSON ? $entry() : null;
            };
            $mock->shouldReceive('company')->andReturnUsing(fn (string $person, string $company) => $company === self::ACME ? $answer($person) : null);
            $mock->shouldReceive('for')->andReturnUsing(fn (string $person) => ($e = $answer($person)) === null ? null : ['person' => ['status' => 'active'], 'companies' => [$e], 'active_company_uuid' => self::ACME]);
        });
    }

    /** @return array<string, mixed> */
    private function boot(?User $user = null): array
    {
        $html = $this->actingAs($user ?? $this->user)->get(route('design.templates.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="templates-boot">(.*?)</script>#s', (string) $html, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string>|null */
    private function forYou(): ?array
    {
        $row = $this->boot()['for_you'];

        return $row === null ? null : array_column($row['templates'], 'slug');
    }

    public function test_every_curated_template_carries_a_known_stage(): void
    {
        $templates = DesignTemplate::withoutGlobalScopes()->where('source', 'curated')->get();
        $this->assertCount(65, $templates);
        foreach ($templates as $t) {
            $stages = (array) ($t->standard['stages'] ?? []);
            $this->assertNotSame([], $stages, $t->slug);
            $this->assertSame([], array_diff($stages, DesignTemplate::STAGES), $t->slug);
        }
        $this->assertSame(['manage'], DesignTemplate::withoutGlobalScopes()->where('slug', 'recruitment-poster-tabs')->first()->standard['stages']);
        $this->assertSame(['start', 'manage'], DesignTemplate::withoutGlobalScopes()->where('slug', 'quotation-clean')->first()->standard['stages']);
    }

    public function test_each_stage_leads_with_four_kinds_made_for_it(): void
    {
        $repo = app(TemplateRepository::class);
        $this->actingAs($this->user);
        foreach (DesignTemplate::STAGES as $stage) {
            $found = $repo->forStage($stage, $this->user);
            $this->assertCount(4, $found, $stage);
            $this->assertCount(4, $found->pluck('kind')->unique(), $stage);
            foreach ($found as $t) {
                $this->assertContains($stage, $t->standard['stages']);
            }
        }
        $this->assertSame([], $repo->forStage('retire', $this->user)->all());
    }

    public function test_the_page_shows_the_row_with_the_reason_and_previews(): void
    {
        $row = $this->boot()['for_you'];
        $this->assertSame('Acme (Pty) Ltd is in the Start stage on InfoDot (level 2, Setting up): from an idea to a business that trades. These templates fit that stage.', $row['reason']);
        $this->assertSame(['business-card-clean', 'logo-wordmark-clean', 'letterhead-a4-clean', 'product-catalogue-clean'], array_column($row['templates'], 'slug'));
        $this->assertNotSame([], $row['templates'][0]['preview']['elements']);

        $this->journey = ['stage' => 'grow', 'stage_name' => 'Grow'];
        $this->assertSame('Acme (Pty) Ltd is in the Grow stage on InfoDot: growing, protecting and handing on the business. These templates fit that stage.', $this->boot()['for_you']['reason']);
    }

    public function test_a_template_in_the_row_is_not_repeated_under_recently_used(): void
    {
        foreach (['business-card-clean', 'menu-a4-elegant'] as $slug) {
            $this->actingAs($this->user)->postJson(route('design.projects.from-brief'), [
                'template' => $slug, 'brief' => ['goal' => 'announce_sale', 'business_name' => 'Acme', 'details' => []],
            ])->assertCreated();
        }

        $boot = $this->boot();
        $this->assertContains('business-card-clean', array_column($boot['for_you']['templates'], 'slug'));
        $this->assertSame(['menu-a4-elegant'], array_column($boot['recent'], 'slug'));
    }

    public function test_there_is_no_row_when_the_stage_is_not_known(): void
    {
        $this->journey = null;
        $this->assertNull($this->forYou());

        $this->journey = ['stage' => 'retire', 'stage_name' => 'Retire'];
        $this->assertNull($this->forYou());

        $this->journey = ['stage' => 'manage', 'stage_name' => 'Manage'];
        $this->allowed = false;
        $this->assertNull($this->forYou());

        $this->allowed = true;
        $this->unreachable = true;
        $this->assertNull($this->forYou());

        $this->unreachable = false;
        config(['dotconnect.enabled' => false]);
        $this->assertNull($this->forYou());
    }

    public function test_there_is_no_row_in_a_personal_workspace(): void
    {
        $this->user->switchTeam($this->user->personalTeam());
        $this->assertNull($this->boot($this->user->fresh())['for_you']);
    }
}
