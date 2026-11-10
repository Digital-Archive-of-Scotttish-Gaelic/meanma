<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/sessionsecurity.php';

models\sessionsecurity::configureErrorHandling();
$bootstrapBufferLevel = ob_get_level();
ob_start();
$bootstrapFailure = null;
try {
    models\sessionsecurity::startSession();
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/include.php';
} catch (Throwable $failure) {
    $bootstrapFailure = $failure;
} finally {
    models\sessionsecurity::configureErrorHandling();
    while (ob_get_level() > $bootstrapBufferLevel) {
        $bootstrapOutput = ob_get_clean();
        if ($bootstrapOutput !== '') {
            error_log('MEANMA suppressed unexpected application bootstrap output');
        }
    }
}

if ($bootstrapFailure !== null) {
    error_log('MEANMA bootstrap failure (' . get_class($bootstrapFailure) . ') at ' . $bootstrapFailure->getFile() . ':' . $bootstrapFailure->getLine());
    http_response_code(500);
    exit('Internal server error');
}
unset($bootstrapBufferLevel, $bootstrapOutput, $bootstrapFailure);
