<?php

declare(strict_types=1);

namespace App\Ai\Services;

use Fiber;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use Webman\Context;
use Webman\Http\Request;
use Workerman\Timer;

/** One non-blocking curl multi handle and one active-only timer per worker. */
final class CozeIo
{
    private static ?CurlMultiHandler $multi = null;
    private static ?int $timer = null;
    private static int $sequence = 0;

    /** @var array<int, Fiber<mixed, mixed, mixed, mixed>> */
    private static array $waiting = [];

    /** @var array<int, ResponseInterface|Throwable> */
    private static array $ready = [];

    public static function handler(): HandlerStack
    {
        self::$multi ??= new CurlMultiHandler(['select_timeout' => 0]);

        return HandlerStack::create(self::$multi);
    }

    /** @param array<string, mixed> $options */
    public static function post(ClientInterface $client, string $path, array $options): ResponseInterface
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            // Standalone CLI callers have no Workerman event loop.
            return $client->request('POST', $path, $options);
        }

        $id = ++self::$sequence;
        self::$waiting[$id] = $fiber;
        try {
            self::$timer ??= Timer::add(0.01, self::tick(...));
            $client->requestAsync('POST', $path, $options)->then(
                static fn (ResponseInterface $response) => self::complete($id, $response),
                static fn (mixed $reason) => self::complete($id, $reason instanceof Throwable ? $reason : new RuntimeException('ai.workflow_failed')),
            );

            // No transaction spans the external call. Release pooled DB/Redis handles
            // while preserving the HTTP request used by middleware and error handling.
            $request = Context::get(Request::class);
            Context::destroy();
            if ($request !== null) {
                Context::set(Request::class, $request);
            }
            $result = Fiber::suspend();
            if ($result instanceof Throwable) {
                throw $result;
            }

            return $result;
        } finally {
            unset(self::$waiting[$id], self::$ready[$id]);
            if (self::$waiting === [] && self::$timer !== null) {
                Timer::del(self::$timer);
                self::$timer = null;
            }
        }
    }

    public static function delay(int $milliseconds): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            usleep($milliseconds * 1000);

            return;
        }
        Timer::delay($milliseconds / 1000, static fn () => self::resume($fiber, null));
        Fiber::suspend();
    }

    private static function complete(int $id, ResponseInterface|Throwable $result): void
    {
        if (isset(self::$waiting[$id])) {
            self::$ready[$id] = $result;
        }
    }

    private static function tick(): void
    {
        try {
            self::$multi?->tick();
            Utils::queue()->run();
        } catch (Throwable) {
            self::$multi = null;
            foreach (self::$waiting as $id => $fiber) {
                self::$ready[$id] ??= new RuntimeException('ai.workflow_failed');
            }
        }

        // Resume business logic outside curl callbacks, never re-enter curl_multi_exec.
        $ready = self::$ready;
        self::$ready = [];
        foreach ($ready as $id => $result) {
            if (isset(self::$waiting[$id])) {
                self::resume(self::$waiting[$id], $result);
            }
        }
    }

    /** @param Fiber<mixed, mixed, mixed, mixed> $fiber */
    private static function resume(Fiber $fiber, ResponseInterface|Throwable|null $value): void
    {
        try {
            $fiber->resume($value);
        } catch (Throwable $error) {
            // Never allow one broken connection to terminate the worker or log the payload.
            error_log('Workflow continuation failed: ' . $error::class);
        }
    }
}
