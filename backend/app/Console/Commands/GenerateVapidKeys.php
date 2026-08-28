<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/**
 * Generate the VAPID key pair that identifies this server to push services.
 *
 * Run once, ever. Rotating the pair orphans every existing subscription.
 */
class GenerateVapidKeys extends Command
{
    protected $signature = 'webpush:vapid';

    protected $description = 'Generate a VAPID key pair for Web Push';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();

        $this->newLine();
        $this->info('VAPID keys generated. Add these to backend/.env:');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);
        $this->newLine();
        $this->info('Nothing to add on the frontend — it reads the public key from');
        $this->info('GET /api/v1/push/key at runtime, so these can be set or changed');
        $this->info('without rebuilding the app.');
        $this->newLine();
        $this->warn('Store the private key like a password, and never rotate it casually —');
        $this->warn('every device that has subscribed would have to subscribe again.');

        return self::SUCCESS;
    }
}
