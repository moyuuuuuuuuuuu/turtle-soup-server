<?php

declare(strict_types=1);

namespace App\Common\Services;

use App\Common\DTO\ProjectMailMessage;
use plugin\saiadmin\service\EmailService;
use RuntimeException;

/** Keeps SaiAdmin's template/result contract while sharing the project's mail gateway. */
final class AdminMailService extends EmailService
{
    /** @return list<array{key:string,value:string}> */
    public static function getConfig(): array
    {
        if (!ProjectMailGateway::configured()) {
            return parent::getConfig();
        }
        return [
            ['key' => 'Host', 'value' => (string) parse_url((string) config('mail.gateway_url'), PHP_URL_HOST)],
            ['key' => 'From', 'value' => (string) config('mail.from_address')],
            ['key' => 'FromName', 'value' => (string) config('mail.from_name')],
        ];
    }

    public static function send(mixed $from, mixed $to, mixed $subject, mixed $content): string
    {
        if (!ProjectMailGateway::configured()) {
            return parent::send($from, $to, $subject, $content);
        }
        if (!config('mail.enabled')) {
            throw new RuntimeException('Mail sending is disabled');
        }
        $recipient = is_array($to) ? ($to[0] ?? '') : $to;
        ProjectMailGateway::fromConfig()->send(
            new ProjectMailMessage((string) $recipient, (string) $subject, html: (string) $content),
            'admin_' . bin2hex(random_bytes(16)),
        );
        return '';
    }
}
