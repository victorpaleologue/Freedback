<?php

declare(strict_types=1);

namespace Freedback;

/** The settings in `config.php`, checked and with defaults filled in. */
final class Config
{
    /** @param array<string,array{0:string,1:string}> $oauthTokens token => [app_id, user_id] */
    private function __construct(
        public readonly string $baseUrl,
        public readonly string $dsn,
        public readonly string $dbUser,
        public readonly string $dbPassword,
        public readonly string $sidecar,
        public readonly bool $corsAllowAll,
        public readonly int $cacheMaxAge,
        public readonly ?string $defaultLicense,
        public readonly array $oauthTokens,
        public readonly string $checkKey,
    ) {
    }

    /** @throws \RuntimeException naming the setting to fix */
    public static function load(string $root): self
    {
        $file = "{$root}/config.php";
        if (!is_file($file)) {
            throw new \RuntimeException('config.php not found: copy config.example.php to config.php and edit it');
        }
        $c = require $file;
        if (!\is_array($c)) {
            throw new \RuntimeException('config.php must return an array, like config.example.php does');
        }

        foreach (['base_url', 'db_host', 'db_name', 'db_user'] as $key) {
            if (!\is_string($c[$key] ?? null) || $c[$key] === '') {
                throw new \RuntimeException("config.php: '{$key}' is missing");
            }
        }
        if (preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $c['base_url']) !== 1) {
            throw new \RuntimeException("config.php: 'base_url' must look like https://feedback.example.com");
        }

        $tokens = $c['oauth_tokens'] ?? [];
        foreach ($tokens as $token => $identity) {
            if (!\is_array($identity) || \count($identity) !== 2 || !array_is_list($identity)) {
                throw new \RuntimeException("config.php: each 'oauth_tokens' entry must be 'token' => ['app', 'user']");
            }
        }

        return new self(
            baseUrl: rtrim($c['base_url'], '/'),
            dsn: \sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'] ?? 3306, $c['db_name']),
            dbUser: $c['db_user'],
            dbPassword: (string) ($c['db_password'] ?? ''),
            sidecar: $c['sidecar'] ?? "{$root}/bin/freedback-sidecar",
            corsAllowAll: (bool) ($c['cors_allow_all'] ?? false),
            cacheMaxAge: max(0, (int) ($c['cache_max_age'] ?? 30)),
            defaultLicense: ($c['default_license'] ?? '') ?: null,
            oauthTokens: $tokens,
            checkKey: (string) ($c['check_key'] ?? ''),
        );
    }
}
