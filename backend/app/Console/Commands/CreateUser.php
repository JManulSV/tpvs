<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Creates an EDITOR or VIEWER account from interactive prompts.
 * Nothing is written unless every answer passes validation.
 */
class CreateUser extends Command
{
    protected $signature = 'users:create';

    protected $description = 'Create a user account (EDITOR or VIEWER) interactively';

    public function handle(): int
    {
        $data = [
            'name' => text(label: 'Nombre'),
            'email' => text(label: 'Correo electrónico'),
            'role' => select(
                label: 'Rol',
                options: array_column(UserRole::cases(), 'value'),
            ),
            'password' => password(label: 'Contraseña (mínimo 8 caracteres)'),
            'password_confirmation' => password(label: 'Repite la contraseña'),
        ];

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role' => ['required', 'in:'.implode(',', array_column(UserRole::cases(), 'value'))],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => UserRole::from($data['role']),
            'password' => $data['password'],
        ]);

        $this->info("Usuario creado: {$data['email']} ({$data['role']}).");

        return self::SUCCESS;
    }
}
