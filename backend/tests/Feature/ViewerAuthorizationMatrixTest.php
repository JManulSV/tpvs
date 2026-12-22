<?php

namespace Tests\Feature;

use App\Enums\AiProcessingStatus;
use App\Enums\RecordSource;
use App\Enums\RecordStatus;
use App\Enums\UserRole;
use App\Models\AiProcessing;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\Image;
use App\Models\Record;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Concerns\BuildsDeliveryPayloads;
use Tests\Support\Concerns\BuildsManualRecords;
use Tests\Support\Concerns\CreatesDeliveries;
use Tests\Support\Concerns\CreatesUsers;
use Tests\Support\Concerns\UploadsImages;
use Tests\TestCase;

/**
 * SPEC 38: every API route that changes data answers 403 to a VIEWER and
 * leaves the database and the private image disk exactly as they were.
 */
class ViewerAuthorizationMatrixTest extends TestCase
{
    use BuildsDeliveryPayloads;
    use BuildsManualRecords;
    use CreatesDeliveries;
    use CreatesUsers;
    use RefreshDatabase;
    use UploadsImages;

    /** Tables any mutating route writes to. */
    private const TABLES = [
        'companies',
        'records',
        'record_details',
        'images',
        'ai_processings',
        'deliveries',
        'delivery_cash_denominations',
        'history_events',
        'history_changes',
    ];

    /** Mutating API routes that are not business mutations and stay open to a VIEWER. */
    private const EXCLUDED_ROUTES = [
        'POST api/auth/login',
        'POST api/auth/logout',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('record_images');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mutatingRoutes(): array
    {
        $routes = [
            'POST api/companies',
            'PUT api/companies/{company}',
            'DELETE api/companies/{company}',
            'POST api/companies/{company}/receivers',
            'PUT api/companies/{company}/receivers/{receiver}',
            'DELETE api/companies/{company}/receivers/{receiver}',
            'POST api/records',
            'POST api/records/from-image',
            'POST api/records/{record}/ai-processing/retry',
            'PUT api/records/{record}',
            'POST api/records/{record}/confirm',
            'DELETE api/records/{record}',
            'POST api/records/{record}/image',
            'PUT api/records/{record}/delivery',
            'POST api/deliveries/{delivery}/document',
        ];

        return array_combine($routes, array_map(static fn (string $route): array => [$route], $routes));
    }

    #[DataProvider('mutatingRoutes')]
    public function test_a_viewer_gets_403_and_nothing_changes(string $route): void
    {
        [$method, $uri, $payload] = $this->requestFor($route);
        $viewer = $this->user(UserRole::VIEWER);

        $before = $this->snapshot();

        $this->actingAs($viewer, 'web')
            ->json($method, $uri, $payload)
            ->assertForbidden();

        $this->assertSame($before, $this->snapshot(), $route.' changed data for a VIEWER.');
    }

    public function test_every_mutating_api_route_is_in_the_matrix(): void
    {
        $registered = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/'))
            ->flatMap(fn (RoutingRoute $route): array => array_map(
                static fn (string $method): string => $method.' '.$route->uri(),
                array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']),
            ))
            ->reject(fn (string $route): bool => in_array($route, self::EXCLUDED_ROUTES, true))
            ->sort()
            ->values()
            ->all();

        $matrix = collect(array_keys(self::mutatingRoutes()))->sort()->values()->all();

        $this->assertSame($matrix, $registered, 'A mutating API route is missing from the VIEWER authorization matrix, or the matrix lists a route that no longer exists.');
    }

    /**
     * Create the route's target and return [method, uri, valid payload].
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    private function requestFor(string $route): array
    {
        return match ($route) {
            'POST api/companies' => ['POST', '/api/companies', ['name' => 'Nueva Empresa']],
            'PUT api/companies/{company}' => (function (): array {
                $company = Company::factory()->create();

                return ['PUT', '/api/companies/'.$company->id, ['name' => 'Otro Nombre']];
            })(),
            'DELETE api/companies/{company}' => (function (): array {
                $company = Company::factory()->create();

                return ['DELETE', '/api/companies/'.$company->id, ['confirm_name' => $company->name]];
            })(),
            'POST api/companies/{company}/receivers' => (function (): array {
                $company = Company::factory()->create();

                return ['POST', '/api/companies/'.$company->id.'/receivers', ['name' => 'Ana López']];
            })(),
            'PUT api/companies/{company}/receivers/{receiver}' => (function (): array {
                $receiver = CompanyReceiver::factory()->create(['name' => 'Ana López']);

                return ['PUT', '/api/companies/'.$receiver->company_id.'/receivers/'.$receiver->id, ['name' => 'Ana Lopez']];
            })(),
            'DELETE api/companies/{company}/receivers/{receiver}' => (function (): array {
                $receiver = CompanyReceiver::factory()->create();

                return ['DELETE', '/api/companies/'.$receiver->company_id.'/receivers/'.$receiver->id, []];
            })(),
            'POST api/records' => (function (): array {
                $company = Company::factory()->create();

                return ['POST', '/api/records', $this->validManualRecordPayload($company->id)];
            })(),
            'POST api/records/from-image' => ['POST', '/api/records/from-image', ['image' => $this->pngUpload()]],
            'POST api/records/{record}/ai-processing/retry' => (function (): array {
                $record = Record::factory()->create([
                    'company_id' => null,
                    'source' => RecordSource::IMAGE,
                    'status' => RecordStatus::ERROR,
                    'year' => null,
                    'week' => null,
                    'week_start_date' => null,
                    'week_end_date' => null,
                ]);
                $image = Image::factory()->for($record)->create();
                AiProcessing::factory()->for($image)->create([
                    'status' => AiProcessingStatus::ERROR,
                    'error_message' => 'AI_PROVIDER_SERVER_ERROR',
                ]);

                return ['POST', '/api/records/'.$record->id.'/ai-processing/retry', []];
            })(),
            'PUT api/records/{record}' => (function (): array {
                $record = $this->createRecordWithDetails(recordAttributes: ['status' => RecordStatus::CONFIRMED]);
                $payload = $this->validManualRecordPayload($record->company_id, [['income' => '200.00']]);

                return ['PUT', '/api/records/'.$record->id, $payload];
            })(),
            'POST api/records/{record}/confirm' => (function (): array {
                $record = $this->createRecordWithDetails(recordAttributes: ['status' => RecordStatus::NEEDS_REVIEW]);

                return ['POST', '/api/records/'.$record->id.'/confirm', []];
            })(),
            'DELETE api/records/{record}' => (function (): array {
                $record = $this->createRecordWithDetails(recordAttributes: ['status' => RecordStatus::NEEDS_REVIEW]);

                return ['DELETE', '/api/records/'.$record->id, []];
            })(),
            'POST api/records/{record}/image' => (function (): array {
                $record = $this->createRecordWithDetails(recordAttributes: ['status' => RecordStatus::NEEDS_REVIEW]);

                return ['POST', '/api/records/'.$record->id.'/image', ['image' => $this->pngUpload()]];
            })(),
            'PUT api/records/{record}/delivery' => (function (): array {
                $record = $this->createRecordWithReturn('9800.00');

                return ['PUT', '/api/records/'.$record->id.'/delivery', $this->validPayload()];
            })(),
            'POST api/deliveries/{delivery}/document' => (function (): array {
                $delivery = $this->createDelivery();
                // A real PNG, so the EDITOR control run of this payload generates the document.
                $png = $this->pngUpload();
                Storage::disk('record_images')->put('matrix.png', $png->get());
                Image::factory()->create([
                    'record_id' => $delivery->record_id,
                    'file_path' => 'matrix.png',
                    'mime_type' => 'image/png',
                ]);

                return ['POST', '/api/deliveries/'.$delivery->id.'/document', [
                    'document_return_amount' => '920.00',
                    'customer_will_give_change' => false,
                ]];
            })(),
        };
    }

    /**
     * Every row of every table a mutation can touch, plus the private image files.
     *
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        $tables = [];

        foreach (self::TABLES as $table) {
            $tables[$table] = DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        }

        $files = Storage::disk('record_images')->allFiles();
        sort($files);

        return ['tables' => $tables, 'files' => $files];
    }
}
