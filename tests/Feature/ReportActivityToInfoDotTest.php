<?php

namespace Tests\Feature;

use App\Models\DesignComment;
use App\Models\DesignReview;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what waits in its Dot.Design projects (pending reviews,
 * for the named reviewer; open comment threads, for the project's owner) with its card figures. No comment text or review note is sent.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    private const HUB = 'https://hub.test';

    private const COMPANY = '99999999-1111-4111-8111-111111111111';

    private const ADMIN = '99999999-2222-4222-8222-222222222222';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'design', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function comment(int $projectId, int $userId, ?int $parent = null, bool $resolved = false): DesignComment
    {
        return DesignComment::create(['design_project_id' => $projectId, 'user_id' => $userId, 'body' => 'The secret price is wrong', 'parent_id' => $parent,
            'resolved_at' => $resolved ? now() : null]);
    }

    public function test_pending_reviews_go_to_the_reviewer_and_open_comments_to_the_projects_owner(): void
    {
        $w = $this->workspace();
        $w['team']->forceFill(['infodot_team_uuid' => self::COMPANY])->save();
        $w['admin']->forceFill(['infodot_user_uuid' => self::ADMIN])->save();
        Carbon::setTestNow('2026-12-07 09:00');
        $offer = $this->project($w['editor'], $w['team'], 'team', ['name' => 'Summer offer']);
        $id = $this->actingAs($w['editor'])->postJson(route('design.projects.reviews.store', $offer), ['reviewer_id' => $w['admin']->id, 'note' => 'Check the secret price'])
            ->assertCreated()->json('review.id');
        $open = $this->comment($offer->id, $w['viewer']->id);
        $this->comment($offer->id, $w['editor']->id, $open->id);
        $this->comment($offer->id, $w['viewer']->id, null, true);

        $archived = $this->project($w['editor'], $w['team'], 'team', ['name' => 'Old']);
        $archived->forceFill(['status' => 'archived'])->save();
        $this->comment($archived->id, $w['viewer']->id);
        $elsewhere = $this->project($w['owner'], $this->company($this->person(), 'Other Ltd'), 'team', ['name' => 'Theirs']);
        $this->comment($elsewhere->id, $w['owner']->id);
        $this->app['auth']->forgetGuards();

        Carbon::setTestNow('2026-12-08 10:00');
        $this->artisan('design:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $this->assertSame(['review-'.$id, 'comments-'.$offer->id], array_column($report['items'], 'id'), 'Not the archived project, nor another company\'s');

        [$ask, $thread] = $report['items'];
        $this->assertSame(['Review the design: Summer offer', 'approval', 'high', 'person', self::ADMIN],
            [$ask['title'], $ask['kind'], $ask['priority'], $ask['audience'], $ask['person']]);
        $this->assertSame(route('design.projects.show', $offer->id), $ask['url']);
        $this->assertSame(['1 open comment: Summer offer', 'reply', 'approvers'], [$thread['title'], $thread['kind'], $thread['audience']]);
        $this->assertStringNotContainsString('secret', json_encode($report), 'No comment text or review note is sent');

        $this->assertSame(['Reviews waiting' => 1, 'Open comments' => 1, 'Projects in review' => 1, 'Approved projects' => 0],
            collect($report['summary'])->pluck('count', 'label')->all());
        $this->assertSame(1, DesignReview::count());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->company($this->person())->forceFill(['infodot_team_uuid' => self::COMPANY])->save();

        config(['dotconnect.enabled' => false]);
        $this->artisan('design:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('design:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'design:report-activity'));
        $this->assertNotNull($event, 'design:report-activity is scheduled');
        $this->assertSame('33 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
