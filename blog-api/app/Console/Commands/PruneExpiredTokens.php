<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

class PruneExpiredTokens extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sanctum:prune-expired 
                            {--hours=24 : The number of hours to retain expired tokens}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Prune expired Sanctum tokens';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $hours = (int)$this->option('hours');
        $cutoff = now()->subHours($hours);

        // Tokens without expires_at never expire, so they are still valid and must stay
        $deletedCount = PersonalAccessToken::where('expires_at', '<', $cutoff)->delete();

        $this->info("Successfully pruned {$deletedCount} expired tokens.");
    }
}
