<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;

/**
 * Changes the password of an existing user and signs them out everywhere.
 * Sessions are stored in the database, so deleting their rows ends each one.
 */
class ResetUserPassword extends Command
{
    protected $signature = 'users:reset-password {email : Correo del usuario}';

    protected $description = 'Reset a user password and close all of that user\'s sessions';

    public function handle(): int
    {
        $email = (string) $this->argument('email');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No existe un usuario con el correo {$email}.");

            return self::FAILURE;
        }

        $data = [
            'password' => password(label: 'Nueva contraseña (mínimo 8 caracteres)'),
            'password_confirmation' => password(label: 'Repite la nueva contraseña'),
        ];

        $validator = Validator::make($data, [
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $data): void {
            $user->forceFill(['password' => $data['password']])->save();

            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        });

        $this->info("Contraseña actualizada para {$user->email}. Sus sesiones abiertas se cerraron.");

        return self::SUCCESS;
    }
}
