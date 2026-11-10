<?php

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

$database = new Tests\Support\TestDatabase();
$temporary = sys_get_temp_dir() . '/meanma-session-http-' . bin2hex(random_bytes(6));
mkdir($temporary, 0700);
$checks = 0;
$process = null;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($message);
};
$request = static function (string $url, ?string $cookie = null, ?array $post = null, array $headers = []): array {
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => $headers]);
    if ($cookie !== null) curl_setopt($handle, CURLOPT_COOKIE, $cookie);
    if ($post !== null) curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $raw = curl_exec($handle);
    if ($raw === false) throw new RuntimeException('Isolated session HTTP request failed');
    $headerSize = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    return ['status' => curl_getinfo($handle, CURLINFO_HTTP_CODE), 'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
};
$cookie = static function (array $response): string {
    preg_match_all('/^Set-Cookie:\s*(ExistingSession=[^;\r\n]*)/mi', $response['headers'], $matches);
    return $matches[1] === [] ? '' : $matches[1][count($matches[1]) - 1];
};
$attributes = static function (array $response, bool $secure) use ($assert): void {
    preg_match_all('/^Set-Cookie:\s*ExistingSession=[^\r\n]*/mi', $response['headers'], $matches);
    $assert($matches[0] !== [], 'Session cookie missing');
    foreach ($matches[0] as $header) {
        $assert((bool)preg_match('/;\s*HttpOnly(?:;|$)/i', $header), 'HttpOnly missing');
        $assert((bool)preg_match('/;\s*SameSite=Lax(?:;|$)/i', $header), 'SameSite=Lax missing');
        $assert((bool)preg_match('/;\s*Secure(?:;|$)/i', $header) === $secure, 'Secure does not match trusted transport');
    }
};

try {
    foreach ([false, true] as $https) {
        $label = $https ? 'https-policy' : 'http-development';
        mkdir($temporary . '/' . $label, 0700);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) throw new RuntimeException('No isolated HTTP port available');
        $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $base = 'http://127.0.0.1:' . $port;
        $environment = array_replace(getenv(), [
            'MEANMA_TEST_HTTPS' => $https ? '1' : '0',
            'MEANMA_COOKIE_SECURE' => '0',
            'MEANMA_APP_ORIGIN' => ($https ? 'https' : 'http') . '://127.0.0.1:' . $port,
            'MEANMA_ALLOW_INSECURE_ORIGIN' => '1',
        ]);
        $process = proc_open([
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'error_log=' . $temporary . '/' . $label . '.errors.log',
            '-d', 'session.save_path=' . $temporary . '/' . $label, '-S', '127.0.0.1:' . $port, __DIR__ . '/session_router.php',
        ], [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/' . $label . '.server.log', 'a'], 2 => ['file', $temporary . '/' . $label . '.server.log', 'a']], $pipes, dirname(__DIR__, 2), $environment);
        if (!is_resource($process)) throw new RuntimeException('Could not start isolated PHP test server');
        fclose($pipes[0]);
        $ready = false;
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $connection = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, 0.1);
            if ($connection !== false) { fclose($connection); $ready = true; break; }
            usleep(50000);
        }
        $assert($ready, 'Isolated HTTP server not ready');
        $state = $request($base . '/session-state');
        $attributes($state, $https);
        $payload = json_decode($state['body'], true, flags: JSON_THROW_ON_ERROR);
        $assert($payload['strict'] === '1', 'Strict mode not set before startup');
        $assert($payload['name'] === 'ExistingSession', 'Configured session name was changed');
        $assert($payload['idempotent'], 'Repeated initialization changed the session ID');
        $assert($payload['display_errors'] === '0' && $payload['log_errors'] === '1', 'Legacy error settings override tracked policy');
        $assert(substr_count(strtolower($state['headers']), 'set-cookie:') === 1, 'Duplicate startup cookies');
        $existing = $cookie($state);
        $resumed = $request($base . '/session-state', $existing);
        $attributes($resumed, $https);
        $assert($cookie($resumed) === $existing, 'Existing session ID was unnecessarily regenerated');
        $assert(json_decode($resumed['body'], true)['visits'] === 2, 'Existing session data lost');
        $forged = $request($base . '/session-state', 'ExistingSession=attackerchosenid123456789');
        $assert($cookie($forged) !== 'ExistingSession=attackerchosenid123456789', 'Strict mode accepted a nonexistent session ID');
        $spoofed = $request($base . '/session-state', null, null, ['X-Forwarded-Proto: ' . ($https ? 'http' : 'https')]);
        $attributes($spoofed, $https);
        $error = $request($base . '/error-policy', $existing);
        $assert($error['body'] === 'OK', 'Internal error details displayed to visitor');
        $assert(str_contains(file_get_contents($temporary . '/' . $label . '.errors.log'), 'Isolated warning'), 'Warning was not logged');
        foreach (['/ajax.php?action=xsearch', '/printSlip.php', '/populateDates.php', '/populateTextDB.php', '/populateWordforms.php', '/xqueryTest.php', '/lemmaEdit.php', '/_insertCitations.php'] as $path) {
            $direct = $request($base . $path);
            $assert(in_array($direct['status'], [302, 401], true), 'Direct entrypoint lost authentication');
            $attributes($direct, $https);
        }
        $login = $request($base . '/index.php?loginAction=loginPage', $existing);
        preg_match('/name="loginAction" value="login".*?name="_csrf" value="([^"]+)"/s', $login['body'], $token);
        $assert(!empty($token[1]), 'Login CSRF token missing');
        $invalid = $request($base . '/index.php', $existing, ['loginAction' => 'login', 'email' => 'active@example.test', 'password' => 'fixture-password', '_csrf' => 'invalid']);
        $assert($invalid['status'] === 403, 'Invalid login CSRF accepted');
        $login = $request($base . '/index.php?loginAction=loginPage', $existing);
        preg_match('/name="loginAction" value="login".*?name="_csrf" value="([^"]+)"/s', $login['body'], $token);
        $authenticated = $request($base . '/index.php', $existing, ['loginAction' => 'login', 'email' => 'active@example.test', 'password' => 'fixture-password', '_csrf' => $token[1]]);
        $assert($authenticated['status'] === 303, 'Login failed');
        $attributes($authenticated, $https);
        $session = $cookie($authenticated);
        $assert($session !== '' && $session !== $existing, 'Login did not regenerate session ID');
        $home = $request($base . '/index.php', $session);
        $assert($home['status'] === 200 && str_contains($home['body'], 'logged in as'), 'Authenticated session not preserved');
        preg_match('/name="loginAction" value="logout".*?name="_csrf" value="([^"]+)"/s', $home['body'], $logoutToken);
        $assert(!empty($logoutToken[1]), 'Logout CSRF missing');
        $invalidLogout = $request($base . '/index.php', $session, ['loginAction' => 'logout']);
        $assert($invalidLogout['status'] === 403, 'Logout without CSRF accepted');
        $logout = $request($base . '/index.php', $session, ['loginAction' => 'logout', '_csrf' => $logoutToken[1]]);
        $assert($logout['status'] === 303, 'Valid logout failed');
        $attributes($logout, $https);
        $assert((bool)preg_match('/^Set-Cookie:.*(?:Max-Age=0|expires=Thu, 01 Jan 1970)/mi', $logout['headers']), 'Logout cookie was not expired');
        $afterLogout = $request($base . '/index.php?m=frequency', $session);
        $assert($afterLogout['status'] === 302, 'Logged-out session retained access');
        proc_terminate($process);
        proc_close($process);
        $process = null;
    }
    echo 'Session HTTP security checks: ' . $checks . PHP_EOL;
    echo 'All session HTTP security checks passed (HTTP transport with trusted Apache HTTPS variables simulated in the isolated fixture).' . PHP_EOL;
} finally {
    if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $database->drop();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($temporary);
}
