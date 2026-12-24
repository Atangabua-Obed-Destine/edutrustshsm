<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Support\Passwords;
use Illuminate\Console\Command;

/**
 * The way back in when the super admin is locked out: whoever can open the
 * school's server gives them a temporary password (round 4, P2).
 */
class ResetAdmin extends Command
{
    protected $signature = 'edutrust:reset-admin
        {email? : The account to open again; left out when there is one super admin}
        {--make-super-admin : Also give the account the Super Admin role, when the school has none left}';

    protected $description = 'Give a locked-out super admin a temporary password';

    public function handle(): int
    {
        $supers = User::where('role', 'super_admin')->orderBy('id')->get();
        $email = $this->argument('email');

        if ($email) {
            $user = User::where('email', $email)->first();
            if (! $user) {
                $this->error("No account has the e-mail {$email}.");

                return self::FAILURE;
            }
            if (! $user->isSuperAdmin() && ! $this->option('make-super-admin')) {
                $this->error("{$user->full_name} is not a super admin. Their password is reset on the Staff screen; to make them super admin as well, add --make-super-admin.");

                return self::FAILURE;
            }
            if (! $user->isSuperAdmin() && $supers->where('is_active', true)->isNotEmpty()) {
                $this->error('The school has a super admin ('.$supers->firstWhere('is_active', true)->email.'). Open that account instead.');

                return self::FAILURE;
            }
        } elseif ($supers->count() === 1) {
            $user = $supers->first();
        } else {
            $this->error($supers->isEmpty() ? 'There is no super admin. Name an account and add --make-super-admin.' : 'Name one of these accounts:');
            $supers->each(fn (User $u) => $this->line("  {$u->email}   {$u->full_name}".($u->is_active ? '' : '   (deactivated)')));

            return self::FAILURE;
        }

        if (! $user->isSuperAdmin()) {
            $user->forceFill(['role' => 'super_admin'])->save();
            $user->roles()->syncWithoutDetaching(Role::where('name', 'super_admin')->pluck('id'));
        }
        $user->forceFill(['is_active' => true])->save();
        Passwords::give($user, $temporary = Passwords::temporary(), 'password_reset_on_server');

        $this->info("{$user->full_name} can sign in again.");
        $this->line("  E-mail:             {$user->email}");
        $this->line("  Temporary password: {$temporary}");
        $this->line('It works once: they choose their own password as soon as they are in.');

        return self::SUCCESS;
    }
}
