<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'https://api.pwnedpasswords.com/*' => Http::response('', 200)
        ]);
    }

    #[Test]
    public function user_can_register_with_valid_data()
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!'
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'user' => ['id', 'name', 'email'],
                'token'
            ]);
    }

    #[Test]
    public function registration_fails_with_invalid_email()
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'invalid-email',
            'password' => 'password123',
            'password_confirmation' => 'password123'
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'error',
                'messages' => ['email']
            ]);
    }

    #[Test]
    public function registration_fails_with_duplicate_email()
    {
        User::factory()->create(['email' => 'existing@example.com']);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'existing@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123'
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'error',
                'messages' => ['email']
            ]);
    }

    #[Test]
    public function user_can_login_with_correct_credentials()
    {
        $user = User::factory()->create([
            'email' => 'test' . uniqid() . '@example.com',
            'password' => Hash::make('password') 
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password' 
        ]);

        $response->assertStatus(200);
    }

    #[Test]
    public function login_fails_with_incorrect_password()
    {
        $user = User::factory()->create([
            'email' => 'test' . uniqid() . '@example.com',
            'password' => Hash::make('correct_password')
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => 'test' . uniqid() . '@example.com',
            'password' => 'wrong_password'
        ]);

        $response->assertStatus(401)
            ->assertJson(['error' => 'The provided credentials are incorrect.']);
    }

    #[Test]
    public function test_strong_password_requirements()
    {
        $weakPasswords = [
            '123456',
            'password',
            'abc123',
            '12345678',
            'ABC123',
            'Password',
        ];

        foreach ($weakPasswords as $password) {
            $response = $this->postJson('/api/auth/register', [
                'name' => 'Test User',
                'email' => 'test' . uniqid() . '@example.com',
                'password' => $password,
                'password_confirmation' => $password
            ]);

            $response->assertStatus(422);

            $responseData = $response->json();
            if (isset($responseData['messages']['password'])) {
                $this->assertNotEmpty($responseData['messages']['password']);
            } else {
                $response->assertJsonValidationErrors(['password']);
            }
        }
        $this->travelTo(now()->addHour());

        // Test strong password
        $strongResponse = $this->postJson('/api/auth/register', [
            'name' => 'Test User',
            'email' => 'strong@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!'
        ]);
        $strongResponse->assertStatus(201);
    }

    #[Test]
    public function login_fails_with_extra_fields()
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'test' . uniqid() . '@example.com',
            'password' => 'password123',
            'invalid_field' => 'should_fail'
        ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['error', 'invalid_fields']);
    }

    #[Test]
    public function authenticated_user_can_logout()
    {
        $user = User::factory()->create();
        
        $token = $user->createToken('test-token', [
            'posts:read',
            'posts:write-own'
        ], now()->addDays(1))->plainTextToken;

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token
        ])->postJson('/api/auth/logout');

        $response->assertStatus(200)
            ->assertJson(['message' => 'Successfully logged out']);

        $this->assertCount(0, $user->tokens);
    }

    #[Test]
    public function unauthenticated_user_cannot_logout()
    {
        $response = $this->postJson('/api/auth/logout');

        $response->assertStatus(401);
    }

    #[Test]
    public function login_revokes_only_own_old_tokens()
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $makeOldToken = function (User $owner) {
            $token = $owner->createToken('old', ['*'], now()->addYear())->accessToken;
            $token->forceFill(['created_at' => now()->subDays(91)])->save();

            return $token;
        };

        $ownOld = $makeOldToken($user);
        $othersOld = $makeOldToken($other);
        $ownExpired = $user->createToken('expired', ['*'], now()->subDay())->accessToken;
        $ownValid = $user->createToken('valid', ['*'], now()->addDay())->accessToken;

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password'
        ])->assertStatus(200);

        $this->assertModelMissing($ownOld);
        $this->assertModelMissing($ownExpired);
        $this->assertModelExists($ownValid);
        $this->assertModelExists($othersOld);
    }

    #[Test]
    public function token_from_login_can_create_a_post()
    {
        $user = User::factory()->create();

        $token = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'password'
        ])->assertStatus(200)->json('token');

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/posts', ['title' => 'My post', 'content' => 'Text'])
            ->assertStatus(201);

        $this->assertDatabaseHas('posts', ['title' => 'My post', 'user_id' => $user->id]);
    }

    #[Test]
    public function token_from_registration_can_create_a_post()
    {
        $token = $this->postJson('/api/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!'
        ])->assertStatus(201)->json('token');

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/posts', ['title' => 'My post', 'content' => 'Text'])
            ->assertStatus(201);
    }

    #[Test]
    public function guest_gets_json_401_on_protected_routes_without_accept_header()
    {
        $requests = [
            ['POST', '/api/posts'],
            ['PUT', '/api/posts/1'],
            ['DELETE', '/api/posts/1'],
            ['POST', '/api/auth/logout'],
        ];

        foreach ($requests as [$method, $url]) {
            $this->call($method, $url)
                ->assertStatus(401)
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => 'Unauthenticated.']);
        }
    }

    #[Test]
    public function issued_tokens_expire_after_seven_days()
    {
        $this->freezeSecond();
        $credentials = ['email' => 'john@example.com', 'password' => 'Password123!'];

        $tokens = [
            'registration' => $this->postJson('/api/auth/register', $credentials + [
                'name' => 'John Doe',
                'password_confirmation' => 'Password123!'
            ])->assertStatus(201)->json('token'),
            'login' => $this->postJson('/api/auth/login', $credentials)->assertStatus(200)->json('token'),
        ];

        $expiresAt = now()->addDays(7);
        foreach (PersonalAccessToken::all() as $token) {
            $this->assertTrue($expiresAt->equalTo($token->expires_at));
        }
        $this->assertDatabaseCount('personal_access_tokens', 2);

        $statusWith = function (string $token) {
            // Forget the user resolved by the previous request
            $this->app['auth']->forgetGuards();

            return $this->postJson('/api/posts', ['title' => 'Post', 'content' => 'Text'], [
                'Authorization' => 'Bearer ' . $token
            ])->status();
        };

        foreach ($tokens as $source => $token) {
            $this->travelTo($expiresAt->copy()->subMinute());
            $this->assertSame(201, $statusWith($token), "Valid token from {$source}");

            $this->travelTo($expiresAt->copy()->addMinute());
            $this->assertSame(401, $statusWith($token), "Expired token from {$source}");
        }
    }
}