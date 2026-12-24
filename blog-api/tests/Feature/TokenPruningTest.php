<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use App\Models\User;

class TokenPruningTest extends TestCase
{
  use RefreshDatabase;

  #[Test]
  public function test_expired_tokens_are_pruned()
  {
    $user = User::factory()->create([
      'email' => 'token_pruning_test_' . uniqid() . '@example.com'
    ]);

    $expiredToken = $user->createToken('test', [
      'posts:read',
      'posts:write-own'
    ], now()->subHours(25));

    $validToken = $user->createToken('test2', [
      'posts:read',
      'posts:write-own'
    ], now()->addHours(2));

    $this->artisan('sanctum:prune-expired', ['--hours' => 24])
      ->assertExitCode(0);

    $this->assertDatabaseMissing('personal_access_tokens', [
      'id' => $expiredToken->accessToken->id
    ]);

    $this->assertDatabaseHas('personal_access_tokens', [
      'id' => $validToken->accessToken->id
    ]);
  }

  #[Test]
  public function test_pruning_keeps_tokens_that_are_still_valid()
  {
    $user = User::factory()->create();

    $withoutExpiry = $user->createToken('no-expiry')->accessToken;
    $withoutExpiry->forceFill(['created_at' => now()->subDays(100)])->save();

    $longLived = $user->createToken('long-lived', ['*'], now()->addYear())->accessToken;
    $longLived->forceFill(['created_at' => now()->subDays(100)])->save();

    $expired = $user->createToken('expired', ['*'], now()->subDays(2))->accessToken;

    $this->artisan('sanctum:prune-expired', ['--hours' => 24])->assertExitCode(0);

    $this->assertModelExists($withoutExpiry);
    $this->assertModelExists($longLived);
    $this->assertModelMissing($expired);
  }

  #[Test]
  public function test_pruning_is_scheduled_daily()
  {
    $events = collect($this->app->make(Schedule::class)->events())
      ->filter(fn ($event) => str_contains($event->command, 'sanctum:prune-expired --hours=24'));

    $this->assertCount(1, $events);
    $this->assertSame('0 0 * * *', $events->first()->expression);
  }
}
