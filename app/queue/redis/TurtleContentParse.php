<?php

declare(strict_types=1);

namespace app\queue\redis;

use App\Ai\Business\ContentParseBusiness;
use Fiber;
use Webman\Context;
use Webman\RedisQueue\Client;
use Webman\RedisQueue\Consumer;

final class TurtleContentParse implements Consumer
{
    public string $queue = 'turtle_content_parse';
    public string $connection = 'default';

    public function consume($data): void
    {
        $paused = false;
        $fiber = new Fiber(function () use ($data, &$paused): void {
            try {
                (new ContentParseBusiness())->process((int) ($data['task_id'] ?? 0));
            } finally {
                Context::destroy();
                if ($paused) {
                    Client::connection($this->connection)->subscribe($this->queue, $this->consume(...));
                }
            }
        });
        $fiber->start();
        if ($fiber->isSuspended()) {
            // Keep the existing single-flight order for paid imports only.
            Client::connection($this->connection)->unsubscribe($this->queue);
            $paused = true;
        }
    }
}
