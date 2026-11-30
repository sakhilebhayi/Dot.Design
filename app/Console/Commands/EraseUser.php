<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesUsers;

/**
 * Handles a person's deletion request when they cannot use "Delete your Dot.Design account" themselves (POPIA s24, request
 * made by email to the Information Officer). Runs the same DeleteUser action, so the same rules apply: refused while the
 * person owns a workspace with other members in it. Asks for confirmation unless --force.
 */
class EraseUser extends Command
{
    protected $signature = 'design:erase-user {email : The email address of the account} {--force : Do not ask for confirmation}';

    protected $description = 'Delete one person\'s Dot.Design account and personal work (POPIA deletion request).';

    public function handle(DeletesUsers $deleter): int
    {
        $user = User::query()->whereRaw('lower(email) = ?', [strtolower(trim((string) $this->argument('email')))])->first();

        if ($user === null) {
            $this->error('No account with that email address.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Delete account #'.$user->id.' and its personal work? This cannot be undone.')) {
            $this->line('Nothing was deleted.');

            return self::FAILURE;
        }

        try {
            $deleter->delete($user);
        } catch (ValidationException $e) {
            $this->error((string) collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info('Account #'.$user->id.' deleted.');

        return self::SUCCESS;
    }
}
