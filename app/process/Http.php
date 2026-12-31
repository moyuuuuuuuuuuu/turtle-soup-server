<?php

declare(strict_types=1);

namespace app\process;

use Fiber;
use Webman\App;
use Workerman\Connection\TcpConnection;

class Http extends App
{
    public function onMessage($connection, $request)
    {
        if ($request->method() !== 'POST' || !in_array(rtrim($request->path(), '/'), ['/api/v1/games/ask', '/api/v1/games/guess'], true)) {
            return parent::onMessage($connection, $request);
        }

        // Keep the entire middleware/response lifecycle local to this request.
        // Only pause this HTTP/1.1 socket, preserving pipelined response order.
        $paused = false;
        $fiber = new Fiber(function () use ($connection, $request, &$paused): void {
            try {
                parent::onMessage($connection, $request);
            } finally {
                if ($paused && $connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                    $connection->resumeRecv();
                }
            }
        });
        $fiber->start();
        if ($fiber->isSuspended()) {
            $connection->pauseRecv();
            $paused = true;
        }

        return null;
    }
}
