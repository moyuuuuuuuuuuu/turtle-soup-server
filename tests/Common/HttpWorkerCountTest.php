<?php

declare(strict_types=1);

namespace Tests\Common;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Webman\Config;

final class HttpWorkerCountTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testOnlyHttpCountChangesAndBlankRestoresDefault(): void
    {
        Config::load(config_path(), ['route', 'container', 'process']);
        foreach (['8', '12', ''] as $value) {
            $process = $this->processConfig($value);
            self::assertSame($value === '' ? cpu_count() * 4 : (int) $value, $process['webman']['count']);
            self::assertSame(1, $process['game.websocket']['count']);
            self::assertSame(1, $process['room.idle-cleanup']['count']);
        }

        foreach (['0', '-1', '8.5', 'many', '129'] as $invalid) {
            try {
                $this->processConfig($invalid);
                self::fail('Invalid worker count accepted');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('WEBMAN_HTTP_WORKERS', $error->getMessage());
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function processConfig(string $value): array
    {
        $_ENV['WEBMAN_HTTP_WORKERS'] = $_SERVER['WEBMAN_HTTP_WORKERS'] = $value;
        putenv('WEBMAN_HTTP_WORKERS=' . $value);

        return require config_path('process.php');
    }
}
