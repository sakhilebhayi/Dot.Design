<?php

namespace Tests\Feature\Security;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\Team;
use App\Models\User;
use App\Services\Integrations\InfoDot\ApplyMembershipChange;
use App\Sso\DesignProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Http\Livewire\UpdateProfileInformationForm;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-1 S-01: when InfoDot owns a person's identity, the email address cannot be changed here, sign-in keeps it in step with
 * InfoDot, and membership changes find the person by InfoDot's user uuid before the email address.
 */
class InfoDotOwnedEmailTest extends TestCase
{
    use RefreshDatabase;

    private function linked(string $email = 'thandi@example.test'): User
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => $email]);
        $user->forceFill(['infodot_user_uuid' => (string) Str::uuid()])->save();

        return $user->fresh();
    }

    public function test_a_linked_account_cannot_change_its_email_address(): void
    {
        $user = $this->linked();

        try {
            app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Thandi M', 'email' => 'someone-else@example.test']);
            $this->fail('The email change was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(UpdateUserProfileInformation::EMAIL_FROM_INFODOT, $e->errors()['email'][0]);
        }

        $this->assertSame('thandi@example.test', $user->fresh()->email);
    }

    public function test_a_linked_account_can_still_change_its_name(): void
    {
        $user = $this->linked();

        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Thandi M', 'email' => 'THANDI@example.test']);

        $this->assertSame('Thandi M', $user->fresh()->name);
        $this->assertSame('thandi@example.test', $user->fresh()->email);
    }

    public function test_with_central_sign_in_on_no_account_can_change_its_email_address(): void
    {
        config(['dotsso.enabled' => true]);
        $user = User::factory()->withPersonalTeam()->create(['email' => 'local@example.test']);

        $this->expectException(ValidationException::class);
        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Local', 'email' => 'colleague@example.test']);
    }

    public function test_the_profile_form_refuses_the_change_and_shows_why(): void
    {
        $this->actingAs($user = $this->linked());

        Livewire::test(UpdateProfileInformationForm::class)
            ->set('state', ['name' => 'Thandi', 'email' => 'colleague@example.test'])
            ->call('updateProfileInformation')
            ->assertHasErrors(['email']);

        $this->assertSame('thandi@example.test', $user->fresh()->email);
    }

    public function test_the_profile_page_shows_the_email_as_read_only_and_no_password_features(): void
    {
        $this->actingAs($this->linked());

        $this->get('/user/profile')->assertOk()
            ->assertSee('comes from your InfoDot account', false)
            ->assertDontSee('Update Password')
            ->assertDontSee('Two Factor Authentication')
            ->assertDontSee('Browser Sessions');
    }

    public function test_a_local_account_without_central_sign_in_keeps_every_profile_feature(): void
    {
        config(['dotsso.enabled' => false]);
        $user = User::factory()->withPersonalTeam()->create(['email' => 'local@example.test']);

        app(UpdateUserProfileInformation::class)->update($user, ['name' => 'Local', 'email' => 'new@example.test']);
        $this->assertSame('new@example.test', $user->fresh()->email);

        $this->actingAs($user->fresh())->get('/user/profile')->assertOk()->assertSee('Update Password');
    }

    public function test_sign_in_brings_the_email_address_back_in_step_with_infodot(): void
    {
        $user = $this->linked('stale@example.test');

        app(DesignProvisioner::class)->afterSignIn($user, ['sub' => $user->infodot_user_uuid, 'email' => 'Thandi@Example.test', 'name' => 'Thandi']);

        $this->assertSame('thandi@example.test', $user->fresh()->email);
    }

    public function test_sign_in_never_takes_an_address_another_account_holds(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);
        $user = $this->linked('mine@example.test');

        app(DesignProvisioner::class)->afterSignIn($user, ['sub' => $user->infodot_user_uuid, 'email' => 'taken@example.test', 'name' => 'X']);

        $this->assertSame('mine@example.test', $user->fresh()->email);
    }

    public function test_a_removal_finds_the_person_by_infodot_uuid_even_when_the_local_address_differs(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $team->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();
        $member = $this->linked('changed-locally@example.test');
        $team->users()->attach($member->id, ['role' => 'editor']);

        app(ApplyMembershipChange::class)([
            'event' => 'member.removed', 'team_uuid' => $team->infodot_team_uuid,
            'email' => 'real@example.test', 'user_uuid' => $member->infodot_user_uuid,
        ]);

        $this->assertFalse($team->fresh()->users()->where('users.id', $member->id)->exists());
    }

    public function test_an_email_match_linked_to_a_different_infodot_user_is_not_touched(): void
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false]);
        $team->forceFill(['infodot_team_uuid' => (string) Str::uuid()])->save();
        $member = $this->linked('shared@example.test');
        $team->users()->attach($member->id, ['role' => 'editor']);

        app(ApplyMembershipChange::class)([
            'event' => 'member.removed', 'team_uuid' => $team->infodot_team_uuid,
            'email' => 'shared@example.test', 'user_uuid' => (string) Str::uuid(),
        ]);

        $this->assertTrue($team->fresh()->users()->where('users.id', $member->id)->exists());
    }
}
