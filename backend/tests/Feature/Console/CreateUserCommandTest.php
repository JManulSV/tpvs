<?php

namespace Tests\Feature\Console;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use Laravel\Prompts\Prompt;
use Tests\TestCase;

class CreateUserCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The container sets APP_ENV=local, so Laravel does not detect unit tests and
        // Laravel Prompts would not fall back to the answers given by expectsQuestion().
        Prompt::fallbackWhen(true);
    }

    private const PASSWORD = 'contrasena-segura-123';

    public function test_creates_an_editor_with_a_hashed_password(): void
    {
        $this->runCreate(email: 'ana@example.com', role: 'EDITOR')
            ->assertExitCode(0);

        $user = User::query()->where('email', 'ana@example.com')->firstOrFail();

        $this->assertSame(UserRole::EDITOR, $user->role);
        $this->assertNotSame(self::PASSWORD, $user->password);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
    }

    public function test_creates_a_viewer(): void
    {
        $this->runCreate(email: 'vista@example.com', role: 'VIEWER')
            ->assertExitCode(0);

        $this->assertSame(
            UserRole::VIEWER,
            User::query()->where('email', 'vista@example.com')->firstOrFail()->role,
        );
    }

    public function test_rejects_a_duplicate_email_without_creating_anything(): void
    {
        User::factory()->create(['email' => 'repetido@example.com']);

        $this->runCreate(email: 'repetido@example.com', role: 'EDITOR')
            ->assertExitCode(1);

        $this->assertSame(1, User::query()->where('email', 'repetido@example.com')->count());
        $this->assertSame(1, User::query()->count());
    }

    public function test_rejects_an_invalid_email_without_creating_anything(): void
    {
        $this->runCreate(email: 'no-es-un-correo', role: 'EDITOR')
            ->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
    }

    public function test_rejects_a_password_shorter_than_eight_characters(): void
    {
        $this->runCreate(email: 'corta@example.com', role: 'EDITOR', password: 'abc1234', confirmation: 'abc1234')
            ->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
    }

    public function test_rejects_a_confirmation_that_does_not_match(): void
    {
        $this->runCreate(email: 'distinta@example.com', role: 'EDITOR', confirmation: 'otra-contrasena-456')
            ->assertExitCode(1);

        $this->assertSame(0, User::query()->count());
    }

    public function test_never_prints_the_password(): void
    {
        $this->runCreate(email: 'silencio@example.com', role: 'EDITOR')
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertExitCode(0);
    }

    /**
     * Runs users:create answering every prompt in order.
     */
    private function runCreate(
        string $email,
        string $role,
        string $password = self::PASSWORD,
        ?string $confirmation = null,
    ): PendingCommand {
        return $this->artisan('users:create')
            ->expectsQuestion('Nombre', 'Usuario de prueba')
            ->expectsQuestion('Correo electrónico', $email)
            ->expectsChoice('Rol', $role, ['EDITOR', 'VIEWER'], true)
            ->expectsQuestion('Contraseña (mínimo 8 caracteres)', $password)
            ->expectsQuestion('Repite la contraseña', $confirmation ?? $password);
    }
}
