<?php

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** EA-1 D-01: a person who signs in through InfoDot (no password here) can delete their own account, confirmed by email. */
class SelfServiceDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function ssoUser(): User
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => 'thandi@example.test']);
        $user->forceFill(['infodot_user_uuid' => (string) Str::uuid()])->save();

        return $user->fresh();
    }

    public function test_the_profile_page_offers_deletion_without_a_password(): void
    {
        $this->actingAs($this->ssoUser())->get('/user/profile')->assertOk()
            ->assertSee('Delete your Dot.Design account')
            ->assertSee('To confirm, type your email address');
    }

    public function test_typing_the_account_email_deletes_the_account_and_signs_out(): void
    {
        $user = $this->ssoUser();

        $this->actingAs($user)->delete(route('design.settings.delete-account'), ['confirm_email' => ' Thandi@Example.test '])
            ->assertSessionHasNoErrors()->assertRedirect('/');

        $this->assertNull($user->fresh());
        $this->assertSame(0, User::count(), 'the deleted row must not be written back by logout');
        $this->assertGuest('web');
    }

    public function test_a_wrong_address_deletes_nothing(): void
    {
        $user = $this->ssoUser();

        $this->actingAs($user)->delete(route('design.settings.delete-account'), ['confirm_email' => 'someone@example.test'])
            ->assertSessionHasErrors('confirm_email');

        $this->assertNotNull($user->fresh());
    }

    public function test_an_owner_of_a_workspace_with_other_people_is_refused_and_told_why(): void
    {
        $user = $this->ssoUser();
        $team = Team::factory()->create(['user_id' => $user->id, 'personal_team' => false, 'name' => 'Zulu Plumbing']);
        $team->users()->attach(User::factory()->create()->id, ['role' => 'editor']);

        $this->actingAs($user)->get('/user/profile')->assertSee('Zulu Plumbing')->assertDontSee('To confirm, type your email address');

        $this->actingAs($user)->delete(route('design.settings.delete-account'), ['confirm_email' => 'thandi@example.test'])
            ->assertSessionHasErrors('confirm_email');
        $this->assertNotNull($user->fresh());
    }

    public function test_a_guest_cannot_reach_it(): void
    {
        $this->delete(route('design.settings.delete-account'), ['confirm_email' => 'x@example.test'])->assertRedirect();
    }

    public function test_the_operator_command_erases_an_account(): void
    {
        $user = $this->ssoUser();

        $this->artisan('design:erase-user', ['email' => 'THANDI@example.test', '--force' => true])->assertSuccessful();
        $this->assertNull($user->fresh());

        $this->artisan('design:erase-user', ['email' => 'nobody@example.test', '--force' => true])->assertFailed();
    }
}
