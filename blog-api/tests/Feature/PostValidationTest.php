<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PostValidationTest extends TestCase
{
    use RefreshDatabase;

    public static function invalidQueries(): array
    {
        return [
            'per_page zero' => ['per_page=0', 'per_page'],
            'per_page negative' => ['per_page=-5', 'per_page'],
            'per_page above limit' => ['per_page=101', 'per_page'],
            'per_page text' => ['per_page=abc', 'per_page'],
            'per_page decimal' => ['per_page=2.5', 'per_page'],
            'per_page array' => ['per_page[]=5', 'per_page'],
            'page zero' => ['page=0', 'page'],
            'page text' => ['page=abc', 'page'],
            'page array' => ['page[]=1', 'page'],
            'page too large to compute an offset' => ['page=9223372036854775807', 'page'],
            'user_id text' => ['user_id=abc', 'user_id'],
            'user_id zero' => ['user_id=0', 'user_id'],
            'user_id array' => ['user_id[]=1', 'user_id'],
            'sort unknown' => ['sort=password', 'sort'],
            'sort array' => ['sort[]=title', 'sort'],
            'direction unknown' => ['direction=up', 'direction'],
            'direction array' => ['direction[]=asc', 'direction'],
            'search array' => ['search[]=a', 'search'],
        ];
    }

    #[Test]
    #[DataProvider('invalidQueries')]
    public function test_invalid_list_parameter_is_rejected(string $query, string $field)
    {
        $this->getJson('/api/posts?' . $query)
            ->assertStatus(422)
            ->assertJsonValidationErrors([$field]);
    }

    #[Test]
    public function test_invalid_list_parameter_is_rejected_without_accept_header()
    {
        $this->get('/api/posts?per_page=-5')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    }

    #[Test]
    public function test_valid_and_empty_list_parameters_are_accepted()
    {
        $user = User::factory()->create();
        Post::factory()->count(12)->create(['user_id' => $user->id, 'title' => 'needle']);

        $this->getJson("/api/posts?search=needle&user_id={$user->id}&sort=title&direction=asc&per_page=5&page=3")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/posts?per_page=1')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->getJson('/api/posts?per_page=100')->assertStatus(200)->assertJsonCount(12, 'data');
        $this->getJson('/api/posts?search=&user_id=&sort=&direction=&per_page=&page=')
            ->assertStatus(200)
            ->assertJsonCount(10, 'data');
    }

    public static function contentSizes(): array
    {
        return [
            'ascii at limit' => [str_repeat('a', 65535), true],
            'ascii over limit' => [str_repeat('a', 65536), false],
            'lithuanian at limit' => [str_repeat('ą', 32767) . 'a', true],
            'lithuanian over limit, but fewer characters' => [str_repeat('ą', 32768), false],
            'over limit only before cleaning' => ['<script>' . str_repeat('x', 70000) . '</script>Safe', true],
            'over limit only after cleaning' => [str_repeat('&', 20000), false],
        ];
    }

    #[Test]
    #[DataProvider('contentSizes')]
    public function test_content_is_limited_to_65535_bytes(string $content, bool $accepted)
    {
        $post = Post::factory()->create(['content' => 'Original']);
        $token = $post->user->createToken('test-token', ['posts:write-own'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);

        $stored = $this->postJson('/api/posts', ['title' => 'New', 'content' => $content]);
        $updated = $this->putJson("/api/posts/{$post->id}", ['content' => $content]);

        if ($accepted) {
            $stored->assertStatus(201);
            $updated->assertStatus(200);
            $this->assertLessThanOrEqual(65535, strlen($post->fresh()->content));
        } else {
            $stored->assertStatus(422)->assertJsonValidationErrors(['content']);
            $updated->assertStatus(422)->assertJsonValidationErrors(['content']);
            $this->assertSame('Original', $post->fresh()->content);
        }
    }

    #[Test]
    public function test_too_long_content_is_rejected_without_accept_header()
    {
        $post = Post::factory()->create();
        $token = $post->user->createToken('test-token', ['posts:write-own'])->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer ' . $token]);
        $content = str_repeat('a', 65536);

        $this->post('/api/posts', ['title' => 'New', 'content' => $content])->assertStatus(422);
        $this->put("/api/posts/{$post->id}", ['content' => $content])->assertStatus(422);
    }
}
