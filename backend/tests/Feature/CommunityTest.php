<?php

namespace Tests\Feature;

use App\Models\CommunityPost;
use App\Models\PostComment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class CommunityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
    }

    public function test_a_traveller_can_publish_a_post(): void
    {
        $author = User::factory()->create();

        $this->actingAs($author, 'sanctum')
            ->postJson('/api/v1/community/posts', ['body' => 'Hunza in October is unreal.', 'type' => 'story'])
            ->assertCreated();

        $this->assertDatabaseHas('community_posts', [
            'user_id' => $author->id,
            'body' => 'Hunza in October is unreal.',
        ]);
    }

    public function test_posting_requires_authentication(): void
    {
        $this->postJson('/api/v1/community/posts', ['body' => 'Anonymous'])->assertUnauthorized();
    }

    public function test_liking_is_idempotent_and_toggles(): void
    {
        $post = CommunityPost::factory()->create();
        $liker = User::factory()->create();

        $this->actingAs($liker, 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/like")
            ->assertOk()
            ->assertJsonPath('is_liked', true)
            ->assertJsonPath('likes_count', 1);

        $this->assertSame(1, $post->fresh()->likes()->count());

        // Toggling back removes it — and never leaves a second row behind.
        $this->actingAs($liker, 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/like")
            ->assertOk()
            ->assertJsonPath('is_liked', false)
            ->assertJsonPath('likes_count', 0);

        $this->assertSame(0, $post->fresh()->likes()->count());
    }

    public function test_a_comment_can_be_added_and_deleted_by_its_author(): void
    {
        $post = CommunityPost::factory()->create();
        $commenter = User::factory()->create();

        $this->actingAs($commenter, 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Beautiful!'])
            ->assertCreated();

        $comment = PostComment::where('user_id', $commenter->id)->sole();

        $this->actingAs($commenter, 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}/comments/{$comment->id}")
            ->assertOk();

        $this->assertSoftDeleted('post_comments', ['id' => $comment->id]);
    }

    public function test_a_post_author_can_moderate_comments_on_their_own_post(): void
    {
        $author = User::factory()->create();
        $post = CommunityPost::factory()->create(['user_id' => $author->id]);
        $commenter = User::factory()->create();

        $this->actingAs($commenter, 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Spam link'])
            ->assertCreated();

        $comment = PostComment::where('user_id', $commenter->id)->sole();

        $this->actingAs($author, 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}/comments/{$comment->id}")
            ->assertOk();

        $this->assertSoftDeleted('post_comments', ['id' => $comment->id]);
    }

    public function test_a_stranger_cannot_delete_someone_elses_comment(): void
    {
        $post = CommunityPost::factory()->create();
        $commenter = User::factory()->create();

        $this->actingAs($commenter, 'sanctum')
            ->postJson("/api/v1/community/posts/{$post->id}/comments", ['body' => 'Mine'])
            ->assertCreated();

        $comment = PostComment::where('user_id', $commenter->id)->sole();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}/comments/{$comment->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('post_comments', ['id' => $comment->id, 'deleted_at' => null]);
    }

    public function test_only_the_author_or_an_admin_can_delete_a_post(): void
    {
        $author = User::factory()->create();
        $post = CommunityPost::factory()->create(['user_id' => $author->id]);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}")
            ->assertForbidden();

        $this->actingAs($author, 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}")
            ->assertOk();

        $this->assertSoftDeleted('community_posts', ['id' => $post->id]);
    }

    public function test_an_admin_can_take_down_any_post(): void
    {
        $post = CommunityPost::factory()->create();

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')
            ->deleteJson("/api/v1/community/posts/{$post->id}")
            ->assertOk();

        $this->assertSoftDeleted('community_posts', ['id' => $post->id]);
    }

    public function test_hidden_posts_and_suspended_authors_drop_out_of_the_feed(): void
    {
        CommunityPost::factory()->create(['body' => 'Normal post']);
        CommunityPost::factory()->hidden()->create(['body' => 'Hidden post']);
        CommunityPost::factory()->create([
            'body' => 'Suspended author post',
            'user_id' => User::factory()->suspended()->create()->id,
        ]);

        $bodies = collect($this->getJson('/api/v1/community/posts')->json('data'))->pluck('body');

        $this->assertContains('Normal post', $bodies->all());
        $this->assertNotContains('Hidden post', $bodies->all());
        $this->assertNotContains('Suspended author post', $bodies->all());
    }

    public function test_the_feed_page_size_is_clamped(): void
    {
        CommunityPost::factory()->count(5)->create();

        // An absurd per_page must not turn into an unbounded query.
        $response = $this->getJson('/api/v1/community/posts?per_page=10000')->assertOk();

        $this->assertLessThanOrEqual(50, $response->json('meta.per_page') ?? 50);
    }
}
