<?php

declare(strict_types=1);

namespace Tests\Common;

use App\Common\DTO\ProjectMailMessage;
use App\Common\DTO\ProjectMailResponse;
use App\Common\Services\ProjectMailGateway;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProjectMailGatewayTest extends TestCase
{
    public function testTransientFailureRetriesTheSameLogicalMessage(): void
    {
        $requests = [];
        $token = str_repeat('a', 43);
        $transport = static function (string $url, array $headers, string $body) use (&$requests): ProjectMailResponse {
            $requests[] = compact('url', 'headers', 'body');
            return count($requests) === 1
                ? new ProjectMailResponse(503, '{"error":"temporary"}')
                : new ProjectMailResponse(202, '{"id":"accepted-mail"}');
        };
        $gateway = new ProjectMailGateway('https://mail.example.test/v1/send', $token, $transport);
        $gateway->send(new ProjectMailMessage('test@example.com', '验证码', 'test-only-code'), 'player_event_123');

        self::assertCount(2, $requests);
        self::assertSame($requests[0], $requests[1]);
        self::assertSame('Bearer ' . $token, $requests[0]['headers']['Authorization']);
        self::assertSame('player_event_123', $requests[0]['headers']['Idempotency-Key']);
        self::assertSame('test-only-code', json_decode($requests[0]['body'], true)['text']);
        self::assertArrayNotHasKey('from', json_decode($requests[0]['body'], true));
    }

    public function testHtmlMessagesPreserveTemplateContent(): void
    {
        $captured = '';
        $transport = static function (string $url, array $headers, string $body) use (&$captured): ProjectMailResponse {
            $captured = $body;
            return new ProjectMailResponse(202, '{"id":"admin-mail"}');
        };
        $gateway = new ProjectMailGateway('https://mail.example.test/v1/send', str_repeat('b', 43), $transport);
        $gateway->send(new ProjectMailMessage('test@example.com', '后台邮件', html: '<p>Test message</p>'), 'admin_event_1');
        self::assertSame('<p>Test message</p>', json_decode($captured, true)['html']);
    }

    public function testRejectionsAndMalformedAcceptanceNeverCountAsSuccess(): void
    {
        foreach ([302, 403, 429, 202] as $status) {
            $calls = 0;
            $transport = static function () use (&$calls, $status): ProjectMailResponse {
                ++$calls;
                return new ProjectMailResponse($status, '{"error":"must-not-leak-code-or-token"}');
            };
            $gateway = new ProjectMailGateway('https://mail.example.test/v1/send', str_repeat('c', 43), $transport);
            try {
                $gateway->send(new ProjectMailMessage('test@example.com', 'Test', 'Test'), 'event_1');
                self::fail('Gateway rejection was accepted');
            } catch (RuntimeException $error) {
                self::assertStringNotContainsString('must-not-leak', $error->getMessage());
            }
            self::assertSame(1, $calls);
        }
    }

    public function testUnsafeEndpointAndCredentialAreRejected(): void
    {
        foreach (['http://example.test/v1/send', 'https://user:password@example.test/v1/send', 'https://example.test/v1/send?token=secret', 'https://example.test/v1/send#secret', ''] as $url) {
            try {
                new ProjectMailGateway($url, str_repeat('d', 43));
                self::fail('Unsafe gateway URL accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('MAIL_GATEWAY_URL', $error->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        new ProjectMailGateway('https://example.test/v1/send', "invalid\r\ncredential");
    }
}
