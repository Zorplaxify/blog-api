<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use App\Models\User;
use App\Models\Post;

class XssPreventionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_xss_prevention_works()
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token', [
            'posts:read',
            'posts:write-own'
        ], now()->addDays(1))->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token
        ])->postJson('/api/posts', [
            'title' => 'Test Post',
            'content' => '<script>alert("XSS")</script>'
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['content'])
            ->assertJson(function ($json) {
                $json->has('errors.content')
                    ->etc();
            });
    }

    #[Test]
    public function test_xss_prevention_with_javascript_url()
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token', [
            'posts:read',
            'posts:write-own'
        ], now()->addDays(1))->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token
        ])->postJson('/api/posts', [
            'title' => 'Test Post',
            'content' => 'Click here: javascript:alert("XSS")'
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['content']);
    }

    #[Test]
    public function test_valid_content_is_accepted()
    {
        $user = User::factory()->create([
            'email' => 'unique-xss-test@example.com'
        ]);
        $token = $user->createToken('test-token', [
            'posts:read',
            'posts:write-own'
        ], now()->addDays(1))->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token
        ])->postJson('/api/posts', [
            'title' => 'Test Post',
            'content' => 'This is safe content without any scripts.'
        ]);

        $response->assertStatus(201);
    }

    private function putAsOwner(Post $post, array $data)
    {
        $token = $post->user->createToken('test-token', ['posts:write-own'])->plainTextToken;

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $token
        ])->putJson("/api/posts/{$post->id}", $data);
    }

    #[Test]
    public function test_update_sanitizes_content_and_keeps_title_as_sent()
    {
        $post = Post::factory()->create();

        $this->putAsOwner($post, [
            'title' => '<b>New</b> title',
            'content' => '<p onclick="alert(1)">Safe</p><script>alert("XSS")</script>'
        ])->assertStatus(200);

        $this->assertDatabaseHas('posts', [
            'id' => $post->id,
            'title' => '<b>New</b> title',
            'content' => '<p>Safe</p>',
        ]);
    }

    #[Test]
    public function test_update_rejects_content_that_is_only_unsafe()
    {
        $post = Post::factory()->create(['content' => 'Original content']);

        $this->putAsOwner($post, ['content' => 'Click here: javascript:alert("XSS")'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['content']);

        $this->assertDatabaseHas('posts', ['id' => $post->id, 'content' => 'Original content']);
    }

    #[Test]
    public function test_partial_update_sanitizes_only_the_sent_field()
    {
        $post = Post::factory()->create(['title' => 'Original title', 'content' => 'Original content']);

        $this->putAsOwner($post, ['title' => '<i>Only</i> title'])->assertStatus(200);
        $this->assertDatabaseHas('posts', [
            'id' => $post->id, 'title' => '<i>Only</i> title', 'content' => 'Original content',
        ]);

        $this->putAsOwner($post, ['content' => '<p>Only content</p><script>x</script>'])->assertStatus(200);
        $this->assertDatabaseHas('posts', [
            'id' => $post->id, 'title' => '<i>Only</i> title', 'content' => '<p>Only content</p>',
        ]);
    }

    #[Test]
    public function test_update_with_non_string_fields_is_a_validation_error()
    {
        $post = Post::factory()->create();

        $this->putAsOwner($post, ['title' => ['a'], 'content' => ['b']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'content']);
    }

    #[Test]
    public function test_title_is_stored_as_plain_text_and_survives_repeated_updates()
    {
        $title = 'Tom & Jerry\'s "best" bits';
        $user = User::factory()->create();
        $token = $user->createToken('test-token', ['posts:write-own'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);

        $response = $this->postJson('/api/posts', ['title' => $title, 'content' => 'Text'])
            ->assertStatus(201);
        $url = '/api/posts/' . $response->json('data.id');

        // Send back exactly what the API returned, as an edit form would
        for ($i = 0; $i < 3; $i++) {
            $response = $this->putJson($url, ['title' => $response->json('data.title')])
                ->assertStatus(200);
        }

        $this->assertSame($title, $response->json('data.title'));
        $this->assertDatabaseHas('posts', ['title' => $title]);
    }

    #[Test]
    public function test_title_with_angle_brackets_is_kept_on_create_and_update()
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token', ['posts:write-own'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);

        foreach (['I <3 PHP', '5<6 rule'] as $title) {
            $id = $this->postJson('/api/posts', ['title' => $title, 'content' => 'Text'])
                ->assertStatus(201)
                ->assertJsonPath('data.title', $title)
                ->json('data.id');
            $this->assertDatabaseHas('posts', ['id' => $id, 'title' => $title]);

            $post = Post::factory()->create(['user_id' => $user->id]);
            $this->putJson("/api/posts/{$post->id}", ['title' => $title])
                ->assertStatus(200)
                ->assertJsonPath('data.title', $title);
            $this->assertDatabaseHas('posts', ['id' => $post->id, 'title' => $title]);
        }
    }

    #[Test]
    public function test_title_is_trimmed_and_still_required()
    {
        $post = Post::factory()->create();

        $this->putAsOwner($post, ['title' => '  Spaced title  '])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Spaced title');

        $this->putAsOwner($post, ['title' => '   '])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['title']);
    }
}
