<?php

declare(strict_types=1);

namespace app\queue\redis;

use App\Auth\Services\SmtpMailer;
use Webman\RedisQueue\Consumer;

final class PlayerEmail implements Consumer
{
    public string $queue = 'player_email';
    public string $connection = 'default';

    public function consume($data): void
    {
        // Existing queued messages predate explicit IDs; their content fingerprint is stable on retry.
        $key = (string) ($data['idempotency_key'] ?? '');
        if ($key === '') {
            $key = 'legacy_' . hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), (string) config('player_auth.email_code_secret'));
        }
        (new SmtpMailer())->send((string) ($data['to'] ?? ''), (string) ($data['subject'] ?? ''), (string) ($data['body'] ?? ''), $key);
    }
}
