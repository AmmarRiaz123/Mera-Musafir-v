<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Chat, itinerary, expenses and checklist. All four are members-only, and the
 * expense settlement is the one piece of real arithmetic in the app.
 */
class TripToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $host;
    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        // Broadcasting is 'null' under test, but events still resolve their
        // payloads; faking keeps these tests about the HTTP contract.
        Event::fake();

        $this->host = User::factory()->create(['name' => 'Host']);
        $this->trip = $this->hostedTrip($this->host);
    }

    // ── Membership gate ────────────────────────────────────────────────

    public static function memberOnlyEndpoints(): array
    {
        return [
            'chat history' => ['get', 'chat/messages'],
            'itinerary' => ['get', 'itinerary'],
            'expenses' => ['get', 'expenses'],
            'checklist' => ['get', 'checklist'],
        ];
    }

    #[DataProvider('memberOnlyEndpoints')]
    public function test_a_non_member_cannot_reach_the_trip_tools(string $verb, string $path): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider, 'sanctum')
            ->json($verb, "/api/v1/trips/{$this->trip->id}/{$path}")
            ->assertStatus(403)
            ->assertJsonPath('message', 'You are not a member of this trip');
    }

    public function test_a_pending_member_is_not_yet_a_member_for_tool_access(): void
    {
        $pending = User::factory()->create();
        $this->seatMember($this->trip, $pending, status: 'pending');

        $this->actingAs($pending, 'sanctum')
            ->getJson("/api/v1/trips/{$this->trip->id}/chat/messages")
            ->assertStatus(403);
    }

    // ── Chat ───────────────────────────────────────────────────────────

    public function test_a_member_can_send_and_read_chat_messages(): void
    {
        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/chat/messages", ['body' => 'Meeting at 6am'])
            ->assertSuccessful();

        $this->actingAs($this->host, 'sanctum')
            ->getJson("/api/v1/trips/{$this->trip->id}/chat/messages")
            ->assertOk()
            ->assertJsonPath('data.0.body', 'Meeting at 6am');
    }

    public function test_a_chat_message_cannot_be_empty_or_overlong(): void
    {
        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/chat/messages", ['body' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('body');

        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/chat/messages", ['body' => str_repeat('a', 1001)])
            ->assertStatus(422)->assertJsonValidationErrors('body');
    }

    // ── Itinerary ──────────────────────────────────────────────────────

    public function test_a_member_can_build_the_itinerary(): void
    {
        $day = $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/itinerary/days", [
                'day_number' => 1,
                'date' => $this->trip->start_date->toDateString(),
            ])
            ->assertSuccessful();

        $dayId = $this->trip->fresh()->itineraryDays()->sole()->id;

        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/itinerary/days/{$dayId}/items", [
                'title' => 'Drive to Hunza',
                'time' => '06:00',
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('itinerary_items', ['title' => 'Drive to Hunza']);
    }

    // ── Checklist ──────────────────────────────────────────────────────

    public function test_a_member_can_add_and_tick_a_checklist_item(): void
    {
        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/checklist", ['title' => 'Power bank'])
            ->assertSuccessful();

        $item = $this->trip->fresh()->checklistItems()->sole();
        $this->assertFalse((bool) $item->is_completed);

        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/checklist/{$item->id}/toggle")
            ->assertSuccessful();

        $this->assertTrue((bool) $item->fresh()->is_completed);
    }

    // ── Expenses & settlement ──────────────────────────────────────────

    public function test_an_equal_split_does_not_make_the_payer_owe_themselves(): void
    {
        $b = User::factory()->create(['name' => 'B']);
        $c = User::factory()->create(['name' => 'C']);
        $this->seatMember($this->trip, $b);
        $this->seatMember($this->trip, $c);

        $response = $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/expenses", [
                'amount' => 3000,
                'description' => 'Fuel',
                'paid_by_id' => $this->host->id,
            ])
            ->assertSuccessful();

        $settlement = $response->json('settlement');

        // Three ways: B and C each owe the host 1000. The host owes nobody.
        $this->assertCount(2, $settlement);

        foreach ($settlement as $txn) {
            $this->assertSame(1000, $txn['amount']);
            $this->assertSame($this->host->id, $txn['to']['id']);
            $this->assertNotSame($txn['from']['id'], $txn['to']['id'], 'Nobody may owe themselves.');
        }
    }

    public function test_settlement_nets_off_mutual_debts_into_one_transfer(): void
    {
        $b = User::factory()->create(['name' => 'B']);
        $this->seatMember($this->trip, $b);

        // Host pays 1000 (B owes host 500), then B pays 400 (host owes B 200).
        // Net: B owes host 300 — one transaction, not two.
        $this->actingAs($this->host, 'sanctum')->postJson("/api/v1/trips/{$this->trip->id}/expenses", [
            'amount' => 1000, 'description' => 'Hotel', 'paid_by_id' => $this->host->id,
        ])->assertSuccessful();

        $response = $this->actingAs($b, 'sanctum')->postJson("/api/v1/trips/{$this->trip->id}/expenses", [
            'amount' => 400, 'description' => 'Snacks', 'paid_by_id' => $b->id,
        ])->assertSuccessful();

        $settlement = $response->json('settlement');

        $this->assertCount(1, $settlement, 'Mutual debts should consolidate into a single transfer.');
        $this->assertSame($b->id, $settlement[0]['from']['id']);
        $this->assertSame($this->host->id, $settlement[0]['to']['id']);
        $this->assertSame(300, $settlement[0]['amount']);
    }

    public function test_a_fully_settled_trip_shows_no_outstanding_transfers(): void
    {
        $b = User::factory()->create(['name' => 'B']);
        $this->seatMember($this->trip, $b);

        $this->actingAs($this->host, 'sanctum')->postJson("/api/v1/trips/{$this->trip->id}/expenses", [
            'amount' => 1000, 'description' => 'Hotel', 'paid_by_id' => $this->host->id,
        ])->assertSuccessful();

        // Settle B's outstanding share.
        $share = \App\Models\ExpenseShare::whereHas('expense', fn ($q) => $q->where('trip_id', $this->trip->id))
            ->where('user_id', $b->id)
            ->sole();

        $response = $this->actingAs($b, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/expenses/shares/{$share->id}/settle")
            ->assertOk();

        $this->assertSame([], $response->json('settlement'));
    }

    public function test_an_expense_requires_a_positive_amount_and_a_description(): void
    {
        $this->actingAs($this->host, 'sanctum')
            ->postJson("/api/v1/trips/{$this->trip->id}/expenses", [
                'amount' => 0,
                'description' => '',
                'paid_by_id' => $this->host->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount', 'description']);
    }
}
