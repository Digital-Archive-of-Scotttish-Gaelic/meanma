<?php

declare(strict_types=1);

namespace Tests\Unit;

use models\sessionsecurity;
use PHPUnit\Framework\TestCase;

final class SessionSecurityTest extends TestCase
{
    /** @dataProvider transportProvider */
    public function testHttpsCannotBeDowngradedByTheDevelopmentOverride(array $server, ?string $override, bool $secure): void
    {
        $before = getenv('MEANMA_COOKIE_SECURE');
        $override === null ? putenv('MEANMA_COOKIE_SECURE') : putenv('MEANMA_COOKIE_SECURE=' . $override);
        try {
            self::assertSame($secure, sessionsecurity::secureCookieRequired($server));
        } finally {
            $before === false ? putenv('MEANMA_COOKIE_SECURE') : putenv('MEANMA_COOKIE_SECURE=' . $before);
        }
    }

    public function transportProvider(): array
    {
        return [
            'secure by default' => [[], null, true],
            'explicit secure development' => [['SERVER_PORT' => '80'], '1', true],
            'local HTTP opt-out' => [['HTTPS' => 'off', 'SERVER_PORT' => '80'], '0', false],
            'HTTPS wins over opt-out' => [['HTTPS' => 'on', 'SERVER_PORT' => '443'], '0', true],
            'HTTPS uppercase' => [['HTTPS' => 'ON'], '0', true],
            'HTTPS numeric' => [['HTTPS' => '1'], '0', true],
            'HTTPS port fallback' => [['SERVER_PORT' => '443'], '0', true],
            'HTTP zero flag' => [['HTTPS' => '0', 'SERVER_PORT' => '80'], '0', false],
            'forwarded header not trusted' => [['SERVER_PORT' => '80', 'HTTP_X_FORWARDED_PROTO' => 'https'], '0', false],
            'forwarded downgrade ignored' => [['HTTPS' => 'on', 'HTTP_X_FORWARDED_PROTO' => 'http'], '0', true],
        ];
    }

    public function testErrorsAreLoggedRatherThanDisplayed(): void
    {
        $before = [];
        foreach (['display_errors', 'display_startup_errors', 'log_errors'] as $name) {
            $before[$name] = ini_get($name);
        }
        $reporting = error_reporting();
        try {
            ini_set('display_errors', '1');
            ini_set('display_startup_errors', '1');
            ini_set('log_errors', '0');
            sessionsecurity::configureErrorHandling();
            self::assertSame('0', ini_get('display_errors'));
            self::assertSame('0', ini_get('display_startup_errors'));
            self::assertSame('1', ini_get('log_errors'));
            self::assertSame(E_ALL, error_reporting());
        } finally {
            foreach ($before as $name => $value) {
                ini_set($name, $value);
            }
            error_reporting($reporting);
        }
    }
}
