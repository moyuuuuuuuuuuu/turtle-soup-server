<?php

declare(strict_types=1);

namespace App\Common\Support;

final class ProductionConfiguration
{
    /**
     * @param array<string, string> $values
     * @return list<string>
     */
    public static function violations(array $values): array
    {
        if (($values['APP_ENV'] ?? '') !== 'production') {
            return [];
        }

        $violations = [];
        if (($values['API_RATE_LIMIT_ENABLED'] ?? '') !== '' && !filter_var($values['API_RATE_LIMIT_ENABLED'], FILTER_VALIDATE_BOOL)) {
            $violations[] = 'API_RATE_LIMIT_ENABLED must be true in production';
        }
        foreach (['GAME_GUEST_CALLS_PER_MINUTE', 'GAME_GUEST_CALLS_PER_DAY', 'GAME_USER_CALLS_PER_MINUTE',
            'GAME_USER_CALLS_PER_DAY', 'GAME_IP_CALLS_PER_MINUTE', 'GAME_IP_CALLS_PER_DAY',
            'GAME_GLOBAL_CALLS_PER_DAY', 'GAME_IP_CONCURRENCY', 'GAME_GLOBAL_CONCURRENCY'] as $name) {
            if (($values[$name] ?? '') !== '' && filter_var($values[$name], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                $violations[] = $name . ' must be a positive integer';
            }
        }
        if (filter_var($values['APP_DEBUG'] ?? 'false', FILTER_VALIDATE_BOOL)) {
            $violations[] = 'APP_DEBUG must be false in production';
        }
        if (filter_var($values['MAIL_ENABLED'] ?? 'false', FILTER_VALIDATE_BOOL)
            && (($values['MAIL_GATEWAY_URL'] ?? '') !== '' || ($values['MAIL_PROJECT_TOKEN'] ?? '') !== '')) {
            $parts = parse_url($values['MAIL_GATEWAY_URL'] ?? '');
            if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                $violations[] = 'MAIL_GATEWAY_URL must be a safe HTTPS endpoint';
            }
            if (preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $values['MAIL_PROJECT_TOKEN'] ?? '') !== 1) {
                $violations[] = 'MAIL_PROJECT_TOKEN is missing or invalid';
            }
        }
        if (filter_var($values['APP_URL'] ?? '', FILTER_VALIDATE_URL) === false
            || !str_starts_with($values['APP_URL'] ?? '', 'https://')) {
            $violations[] = 'APP_URL must use https in production';
        }
        $origins = array_filter(array_map('trim', explode(',', $values['CORS_ALLOWED_ORIGINS'] ?? '')));
        if ($origins === [] || array_filter(
            $origins,
            static fn (string $origin): bool => filter_var($origin, FILTER_VALIDATE_URL) === false
                || !str_starts_with($origin, 'https://')
                || str_contains($origin, '*'),
        ) !== []) {
            $violations[] = 'CORS_ALLOWED_ORIGINS must contain explicit origins';
        }

        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'REDIS_HOST'] as $name) {
            if (trim($values[$name] ?? '') === '') {
                $violations[] = $name . ' is required';
            }
        }
        $secretNames = ['ANONYMOUS_TOKEN_SECRET', 'PLAYER_JWT_SECRET', 'PLAYER_TOKEN_HASH_SECRET', 'PLAYER_EMAIL_CODE_SECRET'];
        foreach ($secretNames as $name) {
            if (strlen($values[$name] ?? '') < 32 || str_contains(strtolower($values[$name] ?? ''), 'change-me')) {
                $violations[] = $name . ' must be an independent secret of at least 32 characters';
            }
        }
        $secrets = array_map(static fn (string $name): string => $values[$name] ?? '', $secretNames);
        if (count(array_unique($secrets)) !== count($secrets)) {
            $violations[] = 'Signing secrets must be unique';
        }
        if (($values['COZE_GAME_DRIVER'] ?? '') !== 'coze') {
            $violations[] = 'COZE_GAME_DRIVER must be coze in production';
        }
        foreach (['COZE_API_TOKEN', 'COZE_QUESTION_JUDGE_WORKFLOW_ID', 'COZE_GUESS_JUDGE_WORKFLOW_ID'] as $name) {
            if (trim($values[$name] ?? '') === '') {
                $violations[] = $name . ' is required';
            }
        }
        if (!filter_var($values['REDIS_QUEUE_ENABLED'] ?? 'false', FILTER_VALIDATE_BOOL)) {
            $violations[] = 'REDIS_QUEUE_ENABLED must be true in production';
        }

        return $violations;
    }
}
