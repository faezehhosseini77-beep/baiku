<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * The only way to make a panel account (B-9): no public sign-up, and no password in code,
 * seeders, arguments or the shell history; the password is only ever typed at the prompt.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'baiku:create-admin
        {--staff : Create a staff account (products and stock) instead of an admin}';

    protected $description = 'Create an admin (or, with --staff, a staff) account for the admin panel';

    public const MIN_PASSWORD = 12;

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->components->error('This command asks for a password, so it only runs interactively (without --no-interaction).');

            return self::FAILURE;
        }

        $role = $this->option('staff') ? UserRole::Staff : UserRole::Admin;
        $this->components->info("New {$role->value} account for the admin panel");

        $data = [
            'name' => trim((string) text(label: 'Name', required: true)),
            'email' => mb_strtolower(trim((string) text(label: 'Email', required: true))),
            'password' => (string) password(label: 'Password (at least '.self::MIN_PASSWORD.' characters, letters and numbers)', required: true),
            'password_confirmation' => (string) password(label: 'Password again', required: true),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:191', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'max:72', 'confirmed', 'different:email', Password::min(self::MIN_PASSWORD)->letters()->numbers()],
        ], [
            'email.unique' => 'An account with this email already exists; it was left unchanged.',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->components->error($message);
            }
            $this->components->warn('Nothing was created.');

            return self::FAILURE;
        }

        $user = new User(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
        $user->role = $role; // role is not fillable on purpose
        $user->email_verified_at = now();
        $user->save();

        $this->components->info("Created {$role->value} #{$user->id} <{$user->email}>. Sign in at ".url('/admin'));

        return self::SUCCESS;
    }
}
