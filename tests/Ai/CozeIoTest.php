<?php

declare(strict_types=1);

namespace Tests\Ai;

use App\Ai\Services\CozeContentParser;
use Fiber;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Webman\Context;
use Workerman\Events\Select;
use Workerman\Timer;

final class CozeIoTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testPendingWorkflowAndRetryYieldToOtherRequestsAndCleanUp(): void
    {
        $loop = new Select();
        Timer::init($loop);
        $a = new Promise();
        $b = new Promise();
        $retry = new Promise();
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $client->expects(self::exactly(3))->method('requestAsync')
            ->with('POST', '/v1/workflow/run', self::isType('array'))
            ->willReturnOnConsecutiveCalls($a, $b, $retry);
        $parser = new CozeContentParser($client, [
            'token' => 'test', 'workflow_id' => 'test', 'retries' => 1, 'retry_delay_ms' => 50,
        ], new NullLogger());
        $events = [];
        foreach (['A', 'B'] as $name) {
            $fiber = new Fiber(static function () use ($name, $parser, &$events): void {
                Context::set(\Webman\Http\Request::class, $name);
                $value = $parser->parse(['question' => $name]);
                $events[] = Context::get(\Webman\Http\Request::class) . $value['answer'];
            });
            $fiber->start();
            self::assertTrue($fiber->isSuspended());
        }

        $a->reject(new ConnectException('offline', new Request('POST', '/')));
        $b->resolve(new Response(200, [], '{"code":0,"data":{"answer":"2"}}'));
        $retry->resolve(new Response(200, [], '{"code":0,"data":{"answer":"1"}}'));
        $loop->delay(0.03, static function () use (&$events): void {
            $events[] = 'heartbeat';
        });
        $remaining = null;
        $loop->delay(0.25, static function () use ($loop, &$remaining): void {
            $remaining = $loop->getTimerCount();
            $loop->stop();
        });
        $loop->run();
        self::assertSame(['B2', 'heartbeat', 'A1'], $events);
        self::assertSame(0, $remaining);
    }
}
