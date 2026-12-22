<?php

namespace Tests\Feature\Deliveries;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\CompanyReceiver;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Concerns\BuildsDeliveryPayloads;
use Tests\TestCase;

/** SPEC 41: received_by_name must be a receiver of the record's company, or the value already saved. */
class DeliveryReceiverTest extends TestCase
{
    use BuildsDeliveryPayloads, RefreshDatabase;

    public function test_a_receiver_of_the_company_is_accepted(): void
    {
        $record = $this->createRecordWithReturn('9800.00');
        CompanyReceiver::factory()->create(['company_id' => $record->company_id, 'name' => 'Ana López']);

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['received_by_name' => 'Ana López']))
            ->assertOk()
            ->assertJsonPath('data.received_by_name', 'Ana López');
    }

    public function test_the_catalog_spelling_is_saved_when_the_typed_name_differs_in_case_or_spaces(): void
    {
        $record = $this->createRecordWithReturn('9800.00');
        CompanyReceiver::factory()->create(['company_id' => $record->company_id, 'name' => 'Ana López']);

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['received_by_name' => '  ana lópez  ']))
            ->assertOk()
            ->assertJsonPath('data.received_by_name', 'Ana López');

        $this->assertDatabaseHas('deliveries', ['record_id' => $record->id, 'received_by_name' => 'Ana López']);
    }

    public function test_a_name_that_is_not_a_receiver_of_the_company_is_rejected(): void
    {
        $record = $this->createRecordWithReturn('9800.00');

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['received_by_name' => 'Persona Libre']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.received_by_name.0', "The receiver must be one of the company's receivers.");

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_a_receiver_of_another_company_is_rejected(): void
    {
        $record = $this->createRecordWithReturn('9800.00');
        $other = Company::factory()->create();
        CompanyReceiver::factory()->create(['company_id' => $other->id, 'name' => 'Ana López']);

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['received_by_name' => 'Ana López']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.received_by_name.0', "The receiver must be one of the company's receivers.");

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_an_empty_receiver_is_accepted_and_stored_as_null(): void
    {
        $record = $this->createRecordWithReturn('9800.00');

        $this->actingAs($this->editor(), 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['received_by_name' => '  ']))
            ->assertOk()
            ->assertJsonPath('data.received_by_name', null);
    }

    public function test_a_saved_name_removed_from_the_catalog_is_kept_on_a_later_save(): void
    {
        $editor = $this->editor();
        $record = $this->createRecordWithReturn('9800.00');

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload())
            ->assertOk()
            ->assertJsonPath('data.received_by_name', 'Juan Perez');

        CompanyReceiver::query()->where('company_id', $record->company_id)->where('name', 'Juan Perez')->delete();

        $this->actingAs($editor, 'web')
            ->putJson('/api/records/'.$record->id.'/delivery', $this->validPayload(['delivered_by_name' => 'Maria Lopez Nueva']))
            ->assertOk()
            ->assertJsonPath('data.received_by_name', 'Juan Perez')
            ->assertJsonPath('data.delivered_by_name', 'Maria Lopez Nueva');

        $this->assertSame('Juan Perez', Delivery::query()->sole()->received_by_name);
    }

    private function editor(): User
    {
        return User::factory()->create(['role' => UserRole::EDITOR]);
    }
}
