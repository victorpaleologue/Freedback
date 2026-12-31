<?php

declare(strict_types=1);

namespace Freedback\Tests;

use Freedback\Config;
use PHPUnit\Framework\TestCase;

/** A mistake in the settings that keep a server private must not open it. */
final class ConfigTest extends TestCase
{
    private const KEY = 'a-long-enough-key-0123456789';

    private function load(array $settings): Config
    {
        $dir = sys_get_temp_dir() . '/freedback-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $settings += ['base_url' => 'https://f.example', 'db_host' => 'h', 'db_name' => 'n', 'db_user' => 'u'];
        file_put_contents("{$dir}/config.php", '<?php return ' . var_export($settings, true) . ';');
        try {
            return Config::load($dir);
        } finally {
            unlink("{$dir}/config.php");
            rmdir($dir);
        }
    }

    public function testKeysAreOptional(): void
    {
        self::assertSame([], $this->load([])->readKeys);
        self::assertSame(['me' => self::KEY], $this->load(['read_keys' => ['me' => self::KEY]])->readKeys);
    }

    public function testTheExampleIsValid(): void
    {
        $example = require dirname(__DIR__) . '/config.example.php';
        self::assertSame([], $this->load($example)->appKeys);
    }

    /** @return array<string,array{0:array}> */
    public static function mistakes(): array
    {
        return [
            'misspelled setting' => [['read_key' => ['me' => self::KEY]]],
            'not a list' => [['read_keys' => self::KEY]],
            'too short' => [['read_keys' => ['me' => 'short']]],
            'empty' => [['app_keys' => ['app' => '']]],
            'with a space' => [['app_keys' => ['app' => self::KEY . ' ']]],
            'same key for both' => [['app_keys' => ['app' => self::KEY], 'read_keys' => ['me' => self::KEY]]],
        ];
    }

    /** @dataProvider mistakes */
    public function testMistakesAreRefused(array $settings): void
    {
        $this->expectException(\RuntimeException::class);
        $this->load($settings);
    }
}
