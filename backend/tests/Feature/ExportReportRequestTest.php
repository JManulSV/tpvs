<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Requests\Reports\ExportReportRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\CreatesUsers;
use Tests\TestCase;

class ExportReportRequestTest extends TestCase
{
    use CreatesUsers, RefreshDatabase;

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('validFormats')]
    public function test_valid_formats_pass(array $data): void
    {
        $this->assertTrue($this->validator(['year' => 2026, ...$data])->passes());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function validFormats(): array
    {
        return [
            'no format' => [[]],
            'resumen' => [['format' => 'resumen']],
            'detallado' => [['format' => 'detallado']],
        ];
    }

    #[DataProvider('invalidFormats')]
    public function test_unknown_formats_fail(string $format): void
    {
        $validator = $this->validator(['year' => 2026, 'format' => $format]);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('format', $validator->errors()->toArray());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFormats(): array
    {
        return [
            'xlsx' => ['xlsx'],
            'uppercase' => ['RESUMEN'],
        ];
    }

    /**
     * The validator alone lets "" through; over HTTP Laravel turns it into
     * null first, so the route answers 422.
     */
    public function test_an_empty_format_is_rejected_over_http(): void
    {
        $this->actingAs($this->user(UserRole::EDITOR), 'web')
            ->getJson('/api/documents/excel?year=2026&format=')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('format');
    }

    public function test_the_report_filters_are_still_validated(): void
    {
        $validator = $this->validator(['month' => 9, 'format' => 'resumen']);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('year', $validator->errors()->toArray());
    }

    public function test_format_defaults_to_resumen(): void
    {
        $request = ExportReportRequest::create('/', 'GET', ['year' => 2026]);
        $user = $this->user(UserRole::VIEWER);
        $request->setUserResolver(fn () => $user);
        $request->setContainer($this->app)->setRedirector($this->app['redirect'])->validateResolved();

        $this->assertSame(ExportReportRequest::FORMAT_SUMMARY, $request->workbookFormat());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validator(array $data): \Illuminate\Validation\Validator
    {
        return Validator::make($data, (new ExportReportRequest)->rules());
    }
}
