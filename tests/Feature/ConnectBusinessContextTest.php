<?php

namespace Tests\Feature;

use App\Events\EcosystemMemberRemoved;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\DesignProject;
use App\Models\DesignShare;
use App\Models\Team;
use App\Models\User;
use App\Sso\DesignProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\KnowsTheDatabase;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies and roles in Dot.Design follow InfoDot while they work, and InfoDot's
 * changes arrive as events that make this app ask InfoDot again. Joining and leaving both go through the sync the
 * older sign-in uses (SyncTeamsFromInfoDot), so a company is left exactly one way and its owner never is. The
 * editor's autosave, its thumbnail and the pictures a page loads never follow. With Connect off (the default) nothing
 * is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;
    use StudioWorld;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /** @var list<string> every statement that changed the database while counting */
    private array $writes = [];

    private bool $counting = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            // The older company check is not what is tested here.
            'ecosystem.entitlement.check' => false,
            'ecosystem.infodot.platform' => 'design',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'design',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();
        // Anything else this app asks another host gets no answer, and nothing leaves the machine.
        Http::fake(['*' => Http::response('', 503)]);

        DB::listen(function ($query): void {
            if ($this->counting && preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
                $this->writes[] = $query->sql;
            }
        });

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function listed(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'design',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('dashboard'));
    }

    /** A company that already exists here, owned by someone else. */
    private function linked(string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = $this->linked($uuid, $name);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function roleHere(Team $team): ?string
    {
        return $this->role($this->user, $team);
    }

    /** A design that belongs to the company, made by its owner and open to the company's people. */
    private function designIn(Team $team): DesignProject
    {
        return $this->project(User::findOrFail($team->user_id), $team, 'team');
    }

    /** The editor's autosave: the page's current revision with nothing changed on it. */
    private function autosave(DesignProject $design): TestResponse
    {
        $page = DB::table('design_canvases')->where('design_project_id', $design->id)->first();

        return $this->actingAs($this->user->fresh())->putJson(route('design.projects.pages.update', [$design->id, $page->id]), ['revision' => (int) $page->revision, 'elements' => []]);
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'design']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    /** @return list<string> the statements that removed a membership row while $work ran */
    private function membershipRemovals(callable $work): array
    {
        $this->writes = [];
        $this->counting = true;
        $work();
        $this->counting = false;

        return array_values(array_filter($this->writes, fn (string $sql) => preg_match('/^\s*delete from "team_user"/i', self::plainSql($sql)) === 1));
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_the_switch_is_off_by_default_and_design_names_itself_as_it_already_does_with_infodot(): void
    {
        $shipped = require base_path('packages/dot-connect/config/dotconnect.php');
        $own = require config_path('dotconnect.php');

        $this->assertFalse($shipped['enabled']);
        $this->assertArrayNotHasKey('enabled', $own);
        $this->assertSame('design', $own['platform']);
        $this->assertStringContainsString('DOTCONNECT_ENABLED=false', (string) file_get_contents(base_path('.env.example')));
    }

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
        $this->assertFalse(Cache::has('dotconnect:unreachable:'.$this->user->id));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->linked(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')], self::ACME);

        app(DesignProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_the_context_is_followed_on_pages_and_livewire_before_the_company_check(): void
    {
        $router = app('router');
        $web = $router->getMiddlewareGroups()['web'];

        $this->assertContains(FollowBusinessContext::class, $web);
        // The company check is not in the web group: it is route middleware, and so runs after the group.
        $this->assertNotContains(EnsureCompanyEntitled::class, $web);

        foreach (['dashboard', 'design.projects.show', 'design.projects.document', 'design.search', 'design.brand.index'] as $name) {
            $stack = $router->gatherRouteMiddleware($router->getRoutes()->getByName($name));

            $this->assertContains(EnsureCompanyEntitled::class, $stack, $name);
            $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $stack, true), array_search(FollowBusinessContext::class, $stack, true), $name);
        }

        // Jetstream's account pages and Livewire's update endpoint are outside the signed-in route group, and follow too.
        $livewire = $router->getRoutes()->getByName('default.livewire.update') ?? $router->getRoutes()->getByName('livewire.update');
        $this->assertNotNull($livewire);
        $this->assertContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($livewire));
        $this->assertContains(FollowBusinessContext::class, $router->gatherRouteMiddleware($router->getRoutes()->getByName('profile.show')));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives(): void
    {
        $team = $this->linked(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $this->autosave($design)->assertNotFound();
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->roleHere($team));
        $this->autosave($design)->assertOk();
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_design_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->user->switchTeam($globex);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'owner', allowed: false), $this->listed(self::GLOBEX, 'Globex', 'viewer', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->roleHere($globex));
        // Nobody is moved during a session: the company check says what happened to this workspace.
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $this->user->switchTeam($team);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
        $this->autosave($design)->assertOk();

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        // An editor that was open on the company's design is refused at its next save, and the page too. The design
        // itself stays with the company.
        $this->autosave($design)->assertNotFound();
        $this->actingAs($this->user->fresh())->get(route('design.projects.show', $design->id))->assertNotFound();
        $this->assertSame($team->id, DB::table('design_projects')->where('id', $design->id)->value('team_id'));
    }

    public function test_a_removal_goes_through_the_sign_in_syncs_own_revocation_exactly_once(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::GLOBEX, 'Globex', 'editor')]);

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
            $this->travel(61)->seconds();
            $this->open()->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($acme));
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
        // Nothing but the membership goes: the company, its link to InfoDot and its other people stay.
        $this->assertSame(self::ACME, $acme->fresh()->infodot_team_uuid);
    }

    public function test_a_company_the_person_owns_here_is_never_left(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->user->switchTeam($team);
        $this->infodotSays([]);
        // The sync's own words for it: the existing path was taken, and it refused.
        $refusals = [];
        Log::listen(function ($logged) use (&$refusals): void {
            if ($logged->message === 'InfoDot no longer lists a company this person owns locally.') {
                $refusals[] = $logged->context;
            }
        });

        $removals = $this->membershipRemovals(function (): void {
            $this->open()->assertOk();
            $this->open()->assertOk();
        });

        $this->assertSame([], $removals);
        $this->assertSame([['team_id' => $team->id, 'user_id' => $this->user->id]], $refusals);
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_role_changed_in_infodot_is_followed_and_an_unknown_role_only_reads(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->roleHere($team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->roleHere($team));
    }

    public function test_an_unchanged_answer_writes_nothing_to_the_database_or_the_session(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $session = session()->all();

        // The page's own writes, with Connect out of the way...
        config(['dotconnect.enabled' => false]);
        $this->writes = [];
        $this->counting = true;
        $this->open()->assertOk();
        $without = $this->writes;

        // ...and the same page with Connect following an answer it has already applied.
        config(['dotconnect.enabled' => true]);
        $this->writes = [];
        $this->open()->assertOk();
        $this->counting = false;

        $this->assertSame($without, $this->writes);
        $this->assertSame($session, session()->all());
        $this->assertSame(1, $this->hub->hits['context']);
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->listed('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL_KEY, true);
    }

    public function test_when_infodot_cannot_be_reached_the_person_carries_on_and_it_is_logged_once_a_minute(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $warnings = 0;
        Log::listen(function ($logged) use (&$warnings): void {
            $warnings += $logged->level === 'warning' && str_starts_with($logged->message, 'Dot Connect: the business context could not be read') ? 1 : 0;
        });

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->open()->assertOk();

        // One attempt and one line, not one per page.
        $this->assertCount(1, $this->hub->requests);
        $this->assertSame(1, $warnings);

        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertCount(2, $this->hub->requests);
        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
    }

    public function test_once_infodot_is_back_its_answer_is_followed_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;
        $this->open()->assertOk();

        $this->hub->down = false;
        $this->infodotSays([]);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'InfoDot is left alone for a minute after it could not be reached');

        $this->travel(FollowBusinessContext::UNREACHABLE_SECONDS + 1)->seconds();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_person_working_through_livewire_or_the_editor_is_told_they_are_signed_out(): void
    {
        $this->infodotSays([], null, 'unverified');
        $livewire = app('router')->getRoutes()->getByName('default.livewire.update') ?? app('router')->getRoutes()->getByName('livewire.update');

        $this->actingAs($this->user->fresh())->withHeaders(['X-Livewire' => 'true'])->post('/'.ltrim($livewire->uri(), '/'), [])->assertUnauthorized();
        $this->assertGuest('web');

        $this->flushHeaders()->actingAs($this->user->fresh())->getJson(route('design.settings.show'))->assertUnauthorized();
        $this->assertGuest('web');
    }

    // ---- the editor's machine paths and the public share page ------------------------------------

    public function test_the_machine_paths_are_exactly_the_autosave_the_thumbnail_and_the_pictures(): void
    {
        $this->assertSame([
            'design.projects.pages.update',
            'design.projects.thumbnail.update',
            'design.projects.thumbnail.upload',
            'design.projects.thumbnail.show',
            'design.projects.assets.file',
            'design.assets.file',
        ], FollowBusinessContext::MACHINE_PATHS);

        // Each is a real route, still behind sign-in and the company check: only the following is skipped.
        foreach (FollowBusinessContext::MACHINE_PATHS as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertContains('auth:sanctum', $route->gatherMiddleware(), $name);
            $this->assertContains(EnsureCompanyEntitled::class, $route->gatherMiddleware(), $name);
        }
    }

    public function test_the_autosave_the_thumbnail_and_the_pictures_never_follow(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $this->infodotSays([]); // InfoDot no longer lists the company: a followed request would remove the person

        $this->writes = [];
        $this->counting = true;
        foreach (range(1, 5) as $_) {
            $this->autosave($design)->assertOk()->assertJson(['status' => 'saved']);
        }
        $this->counting = false;
        $this->assertSame([], array_values(array_filter($this->writes, fn (string $sql) => preg_match('/"(team_user|teams|users|cache|dotconnect_events)"/i', $sql) === 1)));

        $person = $this->actingAs($this->user->fresh());
        $person->get(route('design.projects.thumbnail.show', $design->id))->assertNotFound(); // no thumbnail yet
        $person->get(route('design.projects.assets.file', [$design->id, 999999]))->assertNotFound();
        $person->get(route('design.assets.file', 999999))->assertNotFound();
        $person->call('PUT', route('design.projects.thumbnail.update', $design->id), [], [], [], ['CONTENT_TYPE' => 'image/png', 'HTTP_ACCEPT' => 'application/json'], 'not a picture');
        $person->postJson(route('design.projects.thumbnail.upload', $design->id), []);

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has('dotconnect:applied:'.$this->user->id));
        $this->assertFalse(Cache::has('dotconnect:unreachable:'.$this->user->id));
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        // The next ordinary request follows, and the save after it is refused from the database.
        $this->open()->assertOk();
        $this->autosave($design)->assertNotFound();
    }

    public function test_the_autosave_does_not_wait_on_an_infodot_that_is_down(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $this->hub->down = true;

        $this->autosave($design)->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertFalse(Cache::has('dotconnect:unreachable:'.$this->user->id));
    }

    public function test_a_public_share_page_never_follows_even_for_a_signed_in_visitor(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $token = Str::random(40);
        DesignShare::create(['design_project_id' => $design->id, 'created_by' => $team->user_id, 'token_hash' => hash('sha256', $token), 'permission' => 'view']);
        $this->infodotSays([]);

        $this->get(route('studio.share.show', $token))->assertOk();
        $this->actingAs($this->user->fresh())->get(route('studio.share.show', $token))->assertOk();

        $this->assertSame([], $this->hub->requests);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_one_they_are_working_in(): void
    {
        $acme = $this->linked(self::ACME, 'Acme');
        $globex = $this->linked(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor'), $this->listed(self::GLOBEX, 'Globex', 'admin')], self::GLOBEX);

        app(DesignProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame('editor', $this->roleHere($acme));
        $this->assertSame('admin', $this->roleHere($globex));
        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_at_sign_in_the_answer_is_applied_even_when_it_is_the_one_applied_last(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')], self::ACME);
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);

        app(DesignProvisioner::class)->afterSignIn($this->user->fresh(), ['sub' => self::PERSON]);

        $this->assertSame($acme->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_and_keeps_the_email_in_step_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(DesignProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON, 'email' => 'ada.new@example.test']);

        $person = $this->user->fresh();
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertSame('ada.new@example.test', $person->email);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_and_the_person_leaves_at_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        // No page was opened in between: the open editor's very next save is refused.
        $this->flushHeaders();
        $this->autosave($design)->assertNotFound();
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $id = (string) Str::uuid();

        $removals = $this->membershipRemovals(function () use ($id): void {
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'accepted']);
            $this->deliver('member.removed', self::ACME, self::PERSON, id: $id)->assertOk()->assertExactJson(['status' => 'duplicate']);
            // The same change under a new id (InfoDot sent it again after a failure it only thought it had).
            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, DB::table('dotconnect_events')->where('event_id', $id)->count());
    }

    public function test_a_removal_the_older_membership_webhook_already_applied_is_not_applied_again(): void
    {
        config(['design_integrations.membership.enabled' => true]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);
        $announced = 0;
        Event::listen(EcosystemMemberRemoved::class, function () use (&$announced): void {
            $announced++;
        });

        $removals = $this->membershipRemovals(function (): void {
            $body = (string) json_encode(['event' => 'member.removed', 'team_uuid' => self::ACME, 'user_uuid' => self::PERSON]);
            $timestamp = (string) time();

            $this->call('POST', '/api/ecosystem/membership', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_INFODOT_TIMESTAMP' => $timestamp,
                'HTTP_X_INFODOT_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) config('ecosystem.infodot.secret')),
            ], $body)->assertStatus(202);

            $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();
            $this->flushHeaders();
            $this->open()->assertOk();
        });

        $this->assertCount(1, $removals);
        $this->assertSame(1, $announced);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_a_removal_event_never_detaches_the_companys_owner_here(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = $this->linked(self::ACME, 'Acme');

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->roleHere($team));

        $this->infodotSays([$this->listed(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->roleHere($team));
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'design']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $design = $this->designIn($team);

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->roleHere($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
        // A closed company's designs stay where they are.
        $this->assertSame(1, DB::table('design_projects')->where('id', $design->id)->count());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'design', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
