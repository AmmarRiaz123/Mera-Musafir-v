<?php

namespace Tests\Feature;

use App\Models\BlockedUser;
use App\Models\CommunityPost;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class SafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    // ── Blocking ───────────────────────────────────────────────────────

    public function test_blocking_is_a_toggle_and_shows_up_on_the_block_list(): void
    {
        $me = User::factory()->create();
        $them = User::factory()->create(['name' => 'Blocked Person']);

        $this->actingAs($me, 'sanctum')
            ->postJson("/api/v1/users/{$them->id}/block")
            ->assertOk()
            ->assertJsonPath('blocked', true);

        $this->assertDatabaseHas('blocked_users', ['blocker_id' => $me->id, 'blocked_id' => $them->id]);

        $this->actingAs($me, 'sanctum')
            ->getJson('/api/v1/users/blocked')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Blocked Person');

        // The same endpoint unblocks.
        $this->actingAs($me, 'sanctum')
            ->postJson("/api/v1/users/{$them->id}/block")
            ->assertOk()
            ->assertJsonPath('blocked', false);

        $this->assertDatabaseMissing('blocked_users', ['blocker_id' => $me->id, 'blocked_id' => $them->id]);
    }

    public function test_you_cannot_block_yourself(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me, 'sanctum')
            ->postJson("/api/v1/users/{$me->id}/block")
            ->assertStatus(422);
    }

    public function test_a_blocked_authors_posts_disappear_from_the_feed_both_ways(): void
    {
        $me = User::factory()->create();
        $them = User::factory()->create();

        CommunityPost::factory()->create(['user_id' => $them->id, 'body' => 'Their post']);
        CommunityPost::factory()->create(['user_id' => $me->id, 'body' => 'My post']);

        // Before blocking, both are visible.
        $bodies = collect($this->actingAs($me, 'sanctum')->getJson('/api/v1/community/posts')->json('data'))->pluck('body');
        $this->assertContains('Their post', $bodies->all());

        BlockedUser::create(['blocker_id' => $me->id, 'blocked_id' => $them->id]);

        $bodies = collect($this->actingAs($me, 'sanctum')->getJson('/api/v1/community/posts')->json('data'))->pluck('body');
        $this->assertNotContains('Their post', $bodies->all(), 'A blocked author must vanish from my feed.');
        $this->assertContains('My post', $bodies->all());

        // And the block cuts the other way too — they lose sight of me.
        $bodies = collect($this->actingAs($them, 'sanctum')->getJson('/api/v1/community/posts')->json('data'))->pluck('body');
        $this->assertNotContains('My post', $bodies->all(), 'Blocking must hide me from them as well.');
    }

    // ── Reporting ──────────────────────────────────────────────────────

    public function test_a_user_can_be_reported_once(): void
    {
        $me = User::factory()->create();
        $them = User::factory()->create();

        $this->actingAs($me, 'sanctum')
            ->postJson('/api/v1/report', [
                'reported_id' => $them->id,
                'reported_type' => 'user',
                'reason' => 'harassment',
                'description' => 'Abusive messages.',
            ])
            ->assertCreated();

        $this->assertDatabaseHas('reports', [
            'reporter_id' => $me->id,
            'reported_id' => $them->id,
            'reported_type' => User::class,
            'status' => 'pending',
        ]);

        // A second report on the same subject is refused, so the queue can't be flooded.
        $this->actingAs($me, 'sanctum')
            ->postJson('/api/v1/report', [
                'reported_id' => $them->id,
                'reported_type' => 'user',
                'reason' => 'spam',
            ])
            ->assertStatus(422);

        $this->assertSame(1, Report::count());
    }

    public function test_you_cannot_report_yourself(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me, 'sanctum')
            ->postJson('/api/v1/report', [
                'reported_id' => $me->id,
                'reported_type' => 'user',
                'reason' => 'spam',
            ])
            ->assertStatus(422);
    }

    public function test_a_report_needs_a_known_type_and_reason(): void
    {
        $me = User::factory()->create();

        $this->actingAs($me, 'sanctum')
            ->postJson('/api/v1/report', [
                'reported_id' => User::factory()->create()->id,
                'reported_type' => 'spaceship',
                'reason' => 'vibes',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reported_type', 'reason']);
    }

    public function test_reporting_requires_authentication(): void
    {
        $this->postJson('/api/v1/report', [
            'reported_id' => 1,
            'reported_type' => 'user',
            'reason' => 'spam',
        ])->assertUnauthorized();
    }

    // ── Suspended accounts disappear ───────────────────────────────────

    public function test_a_suspended_users_profile_is_hidden_from_travellers_but_not_admins(): void
    {
        $suspended = User::factory()->suspended()->create();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson("/api/v1/users/{$suspended->id}")
            ->assertNotFound();

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')
            ->getJson("/api/v1/users/{$suspended->id}")
            ->assertOk();
    }

    public function test_a_suspended_user_is_gone_from_people_discovery(): void
    {
        $visible = User::factory()->create(['name' => 'Visible Person']);
        $suspended = User::factory()->suspended()->create(['name' => 'Suspended Person']);

        $names = collect($this->actingAs(User::factory()->create(), 'sanctum')
            ->getJson('/api/v1/users')->json('data'))->pluck('name');

        $this->assertContains('Visible Person', $names->all());
        $this->assertNotContains('Suspended Person', $names->all());
    }
}
