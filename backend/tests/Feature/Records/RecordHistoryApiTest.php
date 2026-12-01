<?php

namespace Tests\Feature\Records;

use App\Enums\HistoryAction;
use App\Enums\UserRole;
use App\Models\Delivery;
use App\Models\HistoryChange;
use App\Models\HistoryEvent;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\Concerns\BuildsManualRecords;
use Tests\TestCase;

class RecordHistoryApiTest extends TestCase
{
    use BuildsManualRecords, RefreshDatabase;

    public function test_editors_and_viewers_read_events_with_user_reason_and_changes(): void
    {
        $record = $this->createRecordWithDetails();
        $editor = User::factory()->create([
            'role' => UserRole::EDITOR,
            'name' => 'History Editor',
            'email' => 'history.editor@example.com',
        ]);
        $event = $this->event($record, $editor, HistoryAction::RECORD_REOPENED, 'Se corrigió el ingreso del movimiento 1', [
            ['status', 'CONFIRMED', 'NEEDS_REVIEW'],
            ['details[1].income', '100.00', '120.00'],
        ]);
        $this->event(Record::factory()->create(), $editor, HistoryAction::RECORD_REVIEWED, 'Otro registro', [
            ['week', '1', '2'],
        ]);

        foreach ([UserRole::EDITOR, UserRole::VIEWER] as $role) {
            $response = $this->actingAs(User::factory()->create(['role' => $role]), 'web')
                ->getJson('/api/records/'.$record->id.'/history')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.total', 1)
                ->assertJsonMissingPath('data.0.user.role')
                ->assertJsonMissingPath('data.0.changes.0.id')
                ->assertJsonMissingPath('data.0.field_name');

            $this->assertSame([
                'id' => $event->id,
                'action' => 'record_reopened',
                'reason' => 'Se corrigió el ingreso del movimiento 1',
                'created_at' => $event->created_at->toISOString(),
                'delivery_id' => null,
                'user' => [
                    'id' => $editor->id,
                    'name' => 'History Editor',
                    'email' => 'history.editor@example.com',
                ],
                'changes' => [
                    ['field_name' => 'status', 'previous_value' => 'CONFIRMED', 'new_value' => 'NEEDS_REVIEW'],
                    ['field_name' => 'details[1].income', 'previous_value' => '100.00', 'new_value' => '120.00'],
                ],
            ], $response->json('data.0'));
        }
    }

    public function test_events_without_changes_return_an_empty_list(): void
    {
        $record = $this->createRecordWithDetails();
        $this->event($record, User::factory()->create(), HistoryAction::RECORD_REVIEWED, 'Guardado sin diferencias');

        $this->actingAs(User::factory()->create(), 'web')
            ->getJson('/api/records/'.$record->id.'/history')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'record_reviewed')
            ->assertJsonPath('data.0.changes', []);
    }

    public function test_changes_keep_their_stored_order_inside_each_event(): void
    {
        $record = $this->createRecordWithDetails();
        $user = User::factory()->create();
        $event = $this->event($record, $user, HistoryAction::RECORD_REOPENED, 'Reapertura', [
            ['status', 'CONFIRMED', 'NEEDS_REVIEW'],
            ['company', 'Acme', 'Beta'],
            ['details[1].income', '100.00', '120.00'],
            ['details[2].order', null, '2'],
        ]);

        $this->actingAs($user, 'web')
            ->getJson('/api/records/'.$record->id.'/history')
            ->assertOk()
            ->assertJsonPath('data.0.id', $event->id)
            ->assertJsonPath('data.0.changes.*.field_name', ['status', 'company', 'details[1].income', 'details[2].order']);
    }

    public function test_events_are_paginated_by_event_and_ordered_most_recent_first(): void
    {
        $record = $this->createRecordWithDetails();
        $user = User::factory()->create(['role' => UserRole::EDITOR]);
        $manyChanges = array_map(static fn (int $n): array => ["details[{$n}].income", null, '1.00'], range(1, 6));

        $oldest = $this->event($record, $user, HistoryAction::RECORD_CREATED, 'oldest', $manyChanges, now()->subMinutes(3));
        $tiedFirst = $this->event($record, $user, HistoryAction::RECORD_REVIEWED, 'tied_first', $manyChanges, now()->subMinute());
        $tiedSecond = $this->event($record, $user, HistoryAction::RECORD_REVIEWED, 'tied_second', [], now()->subMinute());
        $newest = $this->event($record, $user, HistoryAction::RECORD_CONFIRMED, 'newest', $manyChanges, now());
        $this->assertGreaterThan($tiedFirst->id, $tiedSecond->id);

        // per_page counts events, not changes: 4 events carry 18 changes.
        $this->actingAs($user, 'web')
            ->getJson('/api/records/'.$record->id.'/history')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.*.id', [$newest->id, $tiedSecond->id, $tiedFirst->id, $oldest->id])
            ->assertJsonCount(6, 'data.0.changes');

        $this->actingAs($user, 'web')
            ->getJson('/api/records/'.$record->id.'/history?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.*.id', [$tiedFirst->id, $oldest->id])
            ->assertJsonCount(6, 'data.0.changes');

        $this->actingAs($user, 'web')
            ->getJson('/api/records/'.$record->id.'/history?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);
    }

    public function test_delivery_events_are_included_with_their_delivery_id(): void
    {
        $record = $this->createRecordWithDetails();
        $delivery = Delivery::factory()->for($record)->create();
        $user = User::factory()->create();

        $this->event($record, $user, HistoryAction::RECORD_CONFIRMED, 'Registro manual confirmado', [
            ['status', 'NEEDS_REVIEW', 'CONFIRMED'],
        ], now()->subMinutes(2));
        $this->event($record, $user, HistoryAction::DELIVERY_CREATED, 'Preparación de entrega creada', [
            ['delivery_date', null, '2026-09-18'],
            ['denominations[500.00]', null, '2'],
        ], now()->subMinute(), $delivery);
        $this->event($record, $user, HistoryAction::DOCUMENT_GENERATED, 'Documento Word generado', [], now(), $delivery);

        $this->actingAs(User::factory()->create(['role' => UserRole::VIEWER]), 'web')
            ->getJson('/api/records/'.$record->id.'/history')
            ->assertOk()
            ->assertJsonPath('data.*.action', ['document_generated', 'delivery_created', 'record_confirmed'])
            ->assertJsonPath('data.*.delivery_id', [$delivery->id, $delivery->id, null])
            ->assertJsonPath('data.0.changes', [])
            ->assertJsonPath('data.1.changes.1', [
                'field_name' => 'denominations[500.00]',
                'previous_value' => null,
                'new_value' => '2',
            ]);
    }

    public function test_the_number_of_queries_does_not_depend_on_events_or_changes(): void
    {
        $user = User::factory()->create();

        $small = $this->createRecordWithDetails();
        $this->event($small, $user, HistoryAction::RECORD_REVIEWED, 'Uno', [['week', '1', '2']]);

        $large = $this->createRecordWithDetails();
        foreach (range(1, 8) as $n) {
            $this->event(
                $large,
                User::factory()->create(),
                HistoryAction::RECORD_REVIEWED,
                "Evento {$n}",
                array_map(static fn (int $m): array => ["details[{$m}].bank", null, 'LUUM'], range(1, 7)),
            );
        }

        $this->assertSame(
            $this->historyQueryCount($small, $user),
            $this->historyQueryCount($large, $user),
        );
    }

    public function test_record_history_requires_authentication_and_validates_pagination(): void
    {
        $record = $this->createRecordWithDetails();

        $this->getJson('/api/records/'.$record->id.'/history')->assertUnauthorized();

        $user = User::factory()->create(['role' => UserRole::VIEWER]);

        $this->actingAs($user, 'web')
            ->getJson('/api/records/999999/history')
            ->assertNotFound();

        foreach ([
            '/api/records/'.$record->id.'/history?page=0',
            '/api/records/'.$record->id.'/history?per_page=0',
            '/api/records/'.$record->id.'/history?per_page=101',
            '/api/records/'.$record->id.'/history?per_page=not-a-number',
        ] as $url) {
            $this->actingAs($user, 'web')
                ->getJson($url)
                ->assertUnprocessable("Expected validation error for {$url}");
        }
    }

    /**
     * @param  list<array{0: string, 1: string|null, 2: string|null}>  $changes  [field, previous, new]
     */
    private function event(
        Record $record,
        User $user,
        HistoryAction $action,
        string $reason,
        array $changes = [],
        mixed $createdAt = null,
        ?Delivery $delivery = null,
    ): HistoryEvent {
        $event = HistoryEvent::factory()->for($record)->for($user)->create([
            'action' => $action,
            'reason' => $reason,
            'delivery_id' => $delivery?->id,
            'created_at' => $createdAt ?? now(),
        ]);

        foreach ($changes as [$field, $previous, $new]) {
            HistoryChange::factory()->for($event, 'event')->create([
                'field_name' => $field,
                'previous_value' => $previous,
                'new_value' => $new,
            ]);
        }

        return $event->refresh();
    }

    private function historyQueryCount(Record $record, User $user): int
    {
        $this->actingAs($user, 'web');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson('/api/records/'.$record->id.'/history')->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
