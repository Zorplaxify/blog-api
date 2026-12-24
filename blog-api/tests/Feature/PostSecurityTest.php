<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use App\Models\Post;
use App\Models\User;

class PostSecurityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_cache_key_security()
    {
        $response = $this->getJson('/api/posts?search=test&user_id=1');
        $response->assertStatus(200);
        
        $maliciousResponse = $this->getJson('/api/posts?' . http_build_query([
            'search' => 'test',
            'malicious' => str_repeat('a', 10000) 
        ]));
        $maliciousResponse->assertStatus(200);
    }

    #[Test]
    public function test_sql_injection_prevention_in_search()
    {
        $response = $this->getJson('/api/posts?search=test%27; DROP TABLE users--');
        $response->assertStatus(200); 
    }

    #[Test]
    public function test_sql_injection_prevention_in_filters()
    {
        $response = $this->getJson('/api/posts?sort=id; DROP TABLE posts--');
        $response->assertStatus(422); 
    }

    #[Test]
    public function test_token_without_write_ability_cannot_modify_posts()
    {
        $post = Post::factory()->create(['title' => 'Original title']);
        $token = $post->user->createToken('read-only', ['posts:read'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);

        $statuses = [
            'store' => $this->postJson('/api/posts', ['title' => 'New', 'content' => 'New'])->status(),
            'update' => $this->putJson("/api/posts/{$post->id}", ['title' => 'Changed'])->status(),
            'destroy' => $this->deleteJson("/api/posts/{$post->id}")->status(),
        ];

        $this->assertSame(['store' => 403, 'update' => 403, 'destroy' => 403], $statuses);
        $this->assertDatabaseCount('posts', 1);
        $this->assertDatabaseHas('posts', ['id' => $post->id, 'title' => 'Original title']);
    }

    #[Test]
    public function test_token_with_write_ability_can_modify_own_posts()
    {
        $post = Post::factory()->create();
        $token = $post->user->createToken('writer', ['posts:write-own'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);

        $this->postJson('/api/posts', ['title' => 'New', 'content' => 'New'])->assertStatus(201);
        $this->putJson("/api/posts/{$post->id}", ['title' => 'Changed'])->assertStatus(200);
        $this->deleteJson("/api/posts/{$post->id}")->assertStatus(200);
    }

    #[Test]
    public function test_search_combined_with_user_id_returns_only_that_users_posts()
    {
        $user = User::factory()->create();
        $byTitle = Post::factory()->create(['user_id' => $user->id, 'title' => 'needle', 'content' => 'x']);
        $byContent = Post::factory()->create(['user_id' => $user->id, 'title' => 'x', 'content' => 'needle']);
        Post::factory()->create(['user_id' => $user->id, 'title' => 'x', 'content' => 'x']);
        Post::factory()->create(['title' => 'needle', 'content' => 'x']);
        Post::factory()->create(['title' => 'x', 'content' => 'needle']);

        $response = $this->getJson("/api/posts?search=needle&user_id={$user->id}")->assertStatus(200);

        $this->assertEqualsCanonicalizing(
            [$byTitle->id, $byContent->id],
            $response->json('data.*.id')
        );
    }

    #[Test]
    public function test_long_searches_with_same_beginning_do_not_share_cache()
    {
        $prefix = str_repeat('a', 60);
        $first = Post::factory()->create(['title' => $prefix . 'first']);
        $second = Post::factory()->create(['title' => $prefix . 'second']);

        $firstIds = $this->getJson("/api/posts?search={$prefix}first")->json('data.*.id');
        $secondIds = $this->getJson("/api/posts?search={$prefix}second")->json('data.*.id');

        $this->assertSame([$first->id], $firstIds);
        $this->assertSame([$second->id], $secondIds);
    }
}