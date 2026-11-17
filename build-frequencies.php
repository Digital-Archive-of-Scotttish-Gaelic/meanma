<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/models/textidentifier.php';
require_once __DIR__ . '/models/frequencybuilder.php';

try {
    $options = getopt('', ['output:', 'origin:'], $next);
    if (!is_string($options['output'] ?? null) || $next !== $argc) {
        throw new InvalidArgumentException('Usage: php build-frequencies.php --output /private/directory/candidate.xml [--origin http://localhost:8080/exist]');
    }
    $origin = rtrim($options['origin'] ?? 'http://localhost:8080/exist', '/');
    if (!preg_match('~\Ahttps?://(?:\[[0-9a-f:]+\]|[a-z0-9.-]+)(?::[0-9]+)?/exist\z~i', $origin)) {
        throw new InvalidArgumentException('Specify an HTTP or HTTPS Elemental origin ending in /exist.');
    }

    require_once __DIR__ . '/includes/passwords.php';
    $started = hrtime(true);
    $builder = new models\frequencybuilder(
        static function (string $path, $file) use ($origin): int {
            $curl = curl_init($origin . $path);
            curl_setopt_array($curl, [
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
                CURLOPT_USERPWD => EXIST_USER . ':' . EXIST_PASSWORD,
                CURLOPT_HTTPHEADER => ['Accept: application/xml'],
                CURLOPT_FILE => $file,
                CURLOPT_ENCODING => '',
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 95,
            ]);
            if (curl_exec($curl) === false) {
                throw new RuntimeException('Elemental transfer failed: ' . curl_error($curl));
            }
            return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        },
        static fn(int $done, int $total) => printf("Scanned %d/%d XML resources\n", $done, $total)
    );
    $result = $builder->build($options['output']);
    echo json_encode($result + [
        'seconds' => round((hrtime(true) - $started) / 1e9, 3),
        'peak_php_bytes' => memory_get_peak_usage(true),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, 'Frequency build failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
