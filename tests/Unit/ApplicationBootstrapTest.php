<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ApplicationBootstrapTest extends TestCase
{
    public function testTrackedBootstrapConfiguresSessionsAndComposerBeforeDeploymentConfiguration(): void
    {
        $source = file_get_contents(__DIR__ . '/../../includes/applicationBootstrap.php');
        $session = strpos($source, 'models\\sessionsecurity::startSession();');
        $composer = strpos($source, "require_once __DIR__ . '/../vendor/autoload.php';");
        $deployment = strpos($source, "require_once __DIR__ . '/include.php';");
        self::assertIsInt($session);
        self::assertIsInt($composer);
        self::assertIsInt($deployment);
        self::assertLessThan($composer, $session);
        self::assertLessThan($deployment, $composer);
        self::assertSame(2, substr_count($source, 'models\\sessionsecurity::configureErrorHandling();'));
    }

    public function testAllApplicationEntryPointsUseTheAuthoritativeBootstrapBeforeAuthentication(): void
    {
        foreach (['index.php', 'ajax.php', 'printSlip.php', 'populateDates.php', 'populateTextDB.php', 'populateWordforms.php'] as $file) {
            $source = file_get_contents(__DIR__ . '/../../' . $file);
            $bootstrap = strpos($source, '/includes/applicationBootstrap.php');
            $authentication = strpos($source, 'includes/securityBootstrap.php');
            self::assertIsInt($bootstrap, $file);
            self::assertIsInt($authentication, $file);
            self::assertLessThan($authentication, $bootstrap, $file);
            self::assertStringNotContainsString('includes/include.php', $source, $file);
        }
        foreach (['models/slipprint.php', 'migrations/20261022_phase5_user_management.php'] as $file) {
            self::assertStringContainsString('/includes/applicationBootstrap.php', file_get_contents(__DIR__ . '/../../' . $file));
        }
        $header = file_get_contents(__DIR__ . '/../../includes/htmlHeader.php');
        self::assertLessThan(strpos($header, '/securityBootstrap.php'), strpos($header, '/applicationBootstrap.php'));
        self::assertStringNotContainsString('require_once "include.php"', $header);
        foreach (['xqueryTest.php', 'lemmaEdit.php', '_insertCitations.php'] as $file) {
            self::assertStringContainsString('includes/htmlHeader.php', file_get_contents(__DIR__ . '/../../' . $file));
        }
    }

    public function testBootstrapFailureDoesNotExposeDeploymentOutputOrExceptionSecrets(): void
    {
        $result = $this->runDeploymentFixture('<?php ini_set("display_errors", "1"); echo "private-bootstrap-output"; throw new RuntimeException("private-password-and-path");');
        self::assertSame('Internal server error', $result['output']);
        self::assertStringContainsString('MEANMA bootstrap failure', $result['log']);
        self::assertStringContainsString('suppressed unexpected', $result['log']);
        self::assertStringNotContainsString('private-password-and-path', $result['log']);
        self::assertStringNotContainsString('private-bootstrap-output', $result['log']);
    }

    public function testLegacyDeploymentSessionStartRunsOnlyAfterSecureTrackedInitialization(): void
    {
        $result = $this->runDeploymentFixture(
            '<?php $_SESSION["fixtureBeforeLegacy"] = ["active" => session_status() === PHP_SESSION_ACTIVE, "strict" => ini_get("session.use_strict_mode"), "cookie" => session_get_cookie_params()]; session_start(); ini_set("display_errors", "1"); ini_set("log_errors", "0");',
            'echo json_encode(["before" => $_SESSION["fixtureBeforeLegacy"], "display_errors" => ini_get("display_errors"), "log_errors" => ini_get("log_errors")]);'
        );
        $state = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($state['before']['active']);
        self::assertSame('1', $state['before']['strict']);
        self::assertTrue($state['before']['cookie']['secure']);
        self::assertTrue($state['before']['cookie']['httponly']);
        self::assertSame('Lax', $state['before']['cookie']['samesite']);
        self::assertSame('0', $state['display_errors']);
        self::assertSame('1', $state['log_errors']);
    }

    private function runDeploymentFixture(string $deployment, string $after = ''): array
    {
        $root = sys_get_temp_dir() . '/meanma-bootstrap-test-' . bin2hex(random_bytes(6));
        mkdir($root . '/includes', 0700, true);
        mkdir($root . '/models', 0700);
        mkdir($root . '/vendor', 0700);
        copy(__DIR__ . '/../../includes/applicationBootstrap.php', $root . '/includes/applicationBootstrap.php');
        copy(__DIR__ . '/../../models/sessionsecurity.php', $root . '/models/sessionsecurity.php');
        file_put_contents($root . '/vendor/autoload.php', '<?php');
        file_put_contents($root . '/includes/include.php', $deployment);
        file_put_contents($root . '/fixture.php', '<?php $_SERVER["HTTPS"]="on"; putenv("MEANMA_COOKIE_SECURE=0"); require __DIR__ . "/includes/applicationBootstrap.php";' . $after);
        $command = escapeshellarg(PHP_BINARY) . ' -d session.save_path=' . escapeshellarg($root) . ' -d error_log=' . escapeshellarg($root . '/errors.log') . ' ' . escapeshellarg($root . '/fixture.php');
        try {
            exec($command, $output, $status);
            return ['output' => implode("\n", $output), 'log' => is_file($root . '/errors.log') ? file_get_contents($root . '/errors.log') : '', 'status' => $status];
        } finally {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }
}
