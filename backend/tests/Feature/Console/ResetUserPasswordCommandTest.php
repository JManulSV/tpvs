<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Laravel\Prompts\Prompt;
use Tests\TestCase;

class ResetUserPasswordCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The container sets APP_ENV=local, so Laravel does not detect unit tests and
        // Laravel Prompts would not fall back to the answers given by expectsQuestion().
        Prompt::fallbackWhen(true);
    }

    private const NEW_PASSWORD = 'nueva-contrasena-789';

    public function test_changes_the_password_and_closes_only_that_users_sessions(): void
    {
        $target = User::factory()->create(['email' => 'objetivo@example.com']);
        $other = User::factory()->create(['email' => 'otro@example.com']);

        $this->insertSession('sesion-objetivo', $target->id);
        $this->insertSession('sesion-otro', $other->id);

        $this->runReset($target->email)->assertExitCode(0);

        $target->refresh();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $target->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $target->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_fails_when_the_email_does_not_exist(): void
    {
        $this->artisan('users:reset-password', ['email' => 'nadie@example.com'])
            ->assertExitCode(1);
    }

    public function test_rejects_a_short_password_and_keeps_the_old_one(): void
    {
        $user = User::factory()->create(['email' => 'corto@example.com']);
        $previous = $user->password;

        $this->runReset($user->email, password: 'corta', confirmation: 'corta')
            ->assertExitCode(1);

        $this->assertSame($previous, $user->fresh()->password);
    }

    public function test_rejects_a_confirmation_that_does_not_match(): void
    {
        $user = User::factory()->create(['email' => 'distinta@example.com']);
        $previous = $user->password;

        $this->runReset($user->email, confirmation: 'otra-contrasena-000')
            ->assertExitCode(1);

        $this->assertSame($previous, $user->fresh()->password);
    }

    public function test_never_prints_the_password(): void
    {
        $user = User::factory()->create(['email' => 'silencio@example.com']);

        $this->runReset($user->email)
            ->doesntExpectOutputToContain(self::NEW_PASSWORD)
            ->assertExitCode(0);
    }

    /**
     * Runs users:reset-password answering both password prompts.
     */
    private function runReset(
        string $email,
        string $password = self::NEW_PASSWORD,
        ?string $confirmation = null,
    ): PendingCommand {
        return $this->artisan('users:reset-password', ['email' => $email])
            ->expectsQuestion('Nueva contraseña (mínimo 8 caracteres)', $password)
            ->expectsQuestion('Repite la nueva contraseña', $confirmation ?? $password);
    }

    private function insertSession(string $id, int $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => null,
            'user_agent' => null,
            'payload' => '',
            'last_activity' => time(),
        ]);
    }
}
