<?php

namespace Tests\Feature;

use App\Actions\Jetstream\InviteTeamMember;
use App\Http\Controllers\Studio\NotificationController;
use App\Models\DesignReview;
use App\Models\DesignUserSetting;
use App\Models\User;
use App\Notifications\DesignNotice;
use App\Services\Integrations\Contracts\NotificationGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/** EA-3: in-app notifications (E-08), their email copy (E-02, E-05), invitation failures (E-04) and mail config (E-03, E-06). */
class DesignNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    private function texts(User $user): array
    {
        return $user->fresh()->notifications()->get()->map(fn ($n) => $n->data['text'])->all();
    }

    public function test_a_comment_tells_the_owner_and_a_mention_tells_the_person_named_but_never_the_author(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team', ['name' => 'Winter flyer']);

        $this->actingAs($w['editor'])->postJson(route('design.projects.comments.store', $project), ['body' => 'Looks good', 'mentions' => [$w['admin']->id]])->assertCreated();

        $this->assertSame(['Edna Editor commented on Winter flyer'], $this->texts($w['owner']));
        $this->assertSame(['Edna Editor mentioned you on Winter flyer'], $this->texts($w['admin']));
        $this->assertSame([], $this->texts($w['editor']));
        $this->assertSame([], $this->texts($w['viewer']));
    }

    public function test_review_requests_and_decisions_reach_the_right_person(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['editor'], $w['team'], 'team', ['name' => 'Menu']);

        $id = $this->actingAs($w['editor'])->postJson(route('design.projects.reviews.store', $project), ['reviewer_id' => $w['admin']->id])->assertCreated()->json('review.id');
        $this->assertSame(['Edna Editor asked you to review Menu'], $this->texts($w['admin']));

        $this->actingAs($w['admin'])->postJson(route('design.projects.reviews.approve', [$project, DesignReview::findOrFail($id)]))->assertSuccessful();
        $this->assertSame(['Adam Admin reviewed Menu: approved'], $this->texts($w['editor']));
    }

    public function test_access_to_a_private_design_is_announced_to_the_member(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'private', ['name' => 'Board pack']);

        $this->actingAs($w['owner'])->postJson(route('design.projects.grants.store', $project), ['user_id' => $w['viewer']->id, 'level' => 'view'])->assertCreated();
        $this->actingAs($w['owner'])->postJson(route('design.projects.grants.store', $project), ['user_id' => $w['viewer']->id, 'level' => 'view'])->assertCreated();

        $this->assertSame(['Olivia Owner gave you access to Board pack'], $this->texts($w['viewer']), 'once, not again on an unchanged grant');
    }

    public function test_email_goes_out_unless_turned_off_and_dot_notify_covers_comments_and_reviews(): void
    {
        $w = $this->workspace();
        $notice = new DesignNotice(DesignNotice::COMMENT, 1, 'Flyer', 'Edna', '/design/projects/1');

        $this->assertSame(['database', 'mail'], $notice->via($w['owner']));

        DesignUserSetting::updateOrCreate(['user_id' => $w['owner']->id], ['email_notifications' => false]);
        $this->assertSame(['database'], $notice->via($w['owner']));

        DesignUserSetting::updateOrCreate(['user_id' => $w['owner']->id], ['email_notifications' => true]);
        $gateway = \Mockery::mock(NotificationGateway::class);
        $gateway->shouldReceive('enabled')->andReturn(true);
        $this->app->instance(NotificationGateway::class, $gateway);

        $this->assertSame(['database'], $notice->via($w['owner']), 'Dot.Notify sends the email for comments');
        $this->assertSame(['database', 'mail'], (new DesignNotice(DesignNotice::ACCESS_GRANTED, 1, 'Flyer', 'Edna', '/x'))->via($w['owner']));
    }

    public function test_the_email_is_queued_and_the_in_app_copy_is_written_at_once(): void
    {
        Notification::fake();
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team');

        $this->actingAs($w['editor'])->postJson(route('design.projects.comments.store', $project), ['body' => 'Hi'])->assertCreated();

        Notification::assertSentTo($w['owner'], DesignNotice::class, function (DesignNotice $n, array $channels) {
            return $channels === ['database', 'mail'] && $n instanceof ShouldQueue && $n->viaConnections() === ['database' => 'sync'];
        });

        $mail = (new DesignNotice(DesignNotice::REVIEW_REQUESTED, 1, 'Menu', 'Edna', '/design/projects/1'))->toMail($w['owner']);
        $this->assertSame('Edna asked you to review Menu', $mail->subject);
        $this->assertSame(url('/design/projects/1'), $mail->actionUrl);
    }

    public function test_the_bell_lists_them_and_opening_one_marks_it_read_and_goes_to_the_design(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team', ['name' => 'Poster']);
        $this->actingAs($w['editor'])->postJson(route('design.projects.comments.store', $project), ['body' => 'Hi'])->assertCreated();
        $note = $w['owner']->fresh()->notifications()->first();

        $this->actingAs($w['owner'])->get('/dashboard')->assertOk()
            ->assertSee('Notifications, 1 unread', false)
            ->assertSee('Edna Editor commented on Poster');

        $this->actingAs($w['owner'])->get(route('design.notifications.open', $note->id))->assertRedirect(route('design.projects.show', $project, false));
        $this->assertNotNull($note->fresh()->read_at);
        $this->actingAs($w['owner'])->get(route('design.notifications.index'))->assertOk()->assertSee('Edna Editor commented on Poster');
    }

    public function test_someone_elses_notification_is_a_404_and_read_all_only_touches_my_own(): void
    {
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team');
        $this->actingAs($w['editor'])->postJson(route('design.projects.comments.store', $project), ['body' => 'Hi', 'mentions' => [$w['admin']->id]])->assertCreated();
        $ownerNote = $w['owner']->fresh()->notifications()->first();

        $this->actingAs($w['admin'])->get(route('design.notifications.open', $ownerNote->id))->assertNotFound();
        $this->actingAs($w['admin'])->get(route('design.notifications.open', '1'))->assertNotFound();
        $this->actingAs($w['admin'])->post(route('design.notifications.read-all'))->assertRedirect();

        $this->assertNull($ownerNote->fresh()->read_at);
        $this->assertSame(0, $w['admin']->fresh()->unreadNotifications()->count());
    }

    public function test_a_stored_path_is_followed_only_on_this_site(): void
    {
        $fallback = route('design.notifications.index', [], false);

        foreach (['https://evil.example/x', '//evil.example', '/\\evil', '', null] as $bad) {
            $this->assertSame($fallback, NotificationController::safePath($bad));
        }
        $this->assertSame('/design/projects/3', NotificationController::safePath('/design/projects/3'));
    }

    public function test_the_email_switch_saves_from_studio_settings(): void
    {
        $user = $this->person('Pat');

        $this->actingAs($user)->get(route('design.settings'))->assertOk()->assertSee('Email me about activity');
        $this->actingAs($user)->putJson(route('design.settings.update'), ['email_notifications' => false])->assertOk()->assertJsonPath('settings.email_notifications', false);
    }

    public function test_an_invitation_that_cannot_be_emailed_is_not_kept(): void
    {
        $w = $this->workspace();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        try {
            app(InviteTeamMember::class)->invite($w['owner'], $w['team'], 'new.person@example.test', 'editor');
            $this->fail('the failure should be reported');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('could not be sent', $e->errors()['email'][0]);
        }

        $this->assertSame(0, $w['team']->teamInvitations()->count());
    }

    public function test_mail_never_has_an_empty_sender_and_logged_mail_stays_out_of_laravel_log(): void
    {
        $this->assertNotEmpty(config('mail.from.address'));
        $this->assertSame('mail', config('mail.mailers.log.channel'));
        $this->assertStringEndsWith('logs/mail.log', (string) config('logging.channels.mail.path'));
        $this->assertSame(2, config('logging.channels.mail.days'));
    }
}
