<?php

declare(strict_types=1);

namespace App\Common\Services;

use App\Common\Contracts\ProjectMailGatewayInterface;
use App\Common\DTO\ProjectMailMessage;
use App\Common\DTO\ProjectMailResponse;
use Closure;
use RuntimeException;
use Throwable;

final class ProjectMailGateway implements ProjectMailGatewayInterface
{
    /** @param null|Closure(string, array<string,string>, string):ProjectMailResponse $transport */
    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly ?Closure $transport = null,
    ) {
        $parts = parse_url($endpoint);
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('MAIL_GATEWAY_URL must be an HTTPS endpoint without credentials or query parameters');
        }
        if (preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $token) !== 1) {
            throw new RuntimeException('MAIL_PROJECT_TOKEN is missing or invalid');
        }
    }

    public static function configured(): bool
    {
        return (string) config('mail.gateway_url') !== '' || (string) config('mail.project_token') !== '';
    }

    public static function fromConfig(): self
    {
        return new self((string) config('mail.gateway_url'), (string) config('mail.project_token'));
    }

    public function send(ProjectMailMessage $message, string $idempotencyKey): void
    {
        if (filter_var($message->to, FILTER_VALIDATE_EMAIL) === false
            || trim($message->subject) === '' || strlen($message->subject) > 255
            || strpbrk($message->subject, "\r\n") !== false
            || (trim($message->text) === '' && trim($message->html) === '')
            || strlen($message->text) > 100000 || strlen($message->html) > 100000
            || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $idempotencyKey) !== 1) {
            throw new RuntimeException('Invalid mail gateway message');
        }
        $payload = json_encode([
            'to' => $message->to,
            'subject' => $message->subject,
            'text' => $message->text,
            'html' => $message->html,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Idempotency-Key' => $idempotencyKey,
        ];
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $response = $this->transport !== null
                    ? ($this->transport)($this->endpoint, $headers, $payload)
                    : $this->request($headers, $payload);
            } catch (Throwable) {
                if ($attempt === 0) {
                    continue;
                }
                throw new RuntimeException('Mail gateway connection failed');
            }
            if ($response->status >= 500 && $attempt === 0) {
                continue;
            }
            if ($response->status !== 202) {
                throw new RuntimeException('Mail gateway rejected message (HTTP ' . $response->status . ')');
            }
            $accepted = json_decode($response->body, true);
            if (strlen($response->body) > 4096 || !is_array($accepted)
                || !is_string($accepted['id'] ?? null) || trim($accepted['id']) === '') {
                throw new RuntimeException('Mail gateway did not confirm message acceptance');
            }
            return;
        }
        throw new RuntimeException('Mail gateway request failed');
    }

    /** @param array<string,string> $headers */
    private function request(array $headers, string $payload): ProjectMailResponse
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $payload,
                'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ]);
        $http_response_header = [];
        $body = @file_get_contents($this->endpoint, false, $context, 0, 4097);
        if ($body === false) {
            throw new RuntimeException('Mail gateway connection failed');
        }
        $status = 0;
        foreach ($http_response_header as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        return new ProjectMailResponse($status, $body);
    }
}
