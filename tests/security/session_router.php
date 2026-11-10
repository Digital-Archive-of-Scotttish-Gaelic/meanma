<?php

declare(strict_types=1);

if (getenv('MEANMA_TEST_DATABASE') !== '1' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
chdir($root);
$_SERVER['HTTPS'] = getenv('MEANMA_TEST_HTTPS') === '1' ? 'on' : 'off';
if ($_SERVER['HTTPS'] === 'on') {
    $_SERVER['SERVER_PORT'] = '443';
}
ini_set('session.use_strict_mode', '0');
ini_set('session.cookie_secure', '0');
ini_set('session.cookie_httponly', '0');
ini_set('session.cookie_samesite', '');
ini_set('session.name', 'ExistingSession');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path, ['/session-state', '/error-policy'], true)) {
    require $root . '/includes/applicationBootstrap.php';
    if ($path === '/error-policy') {
        trigger_error('Isolated warning: /private/fixture/internal-path', E_USER_WARNING);
        echo 'OK';
        exit;
    }
    $before = session_id();
    models\sessionsecurity::startSession();
    $_SESSION['fixtureVisits'] = ($_SESSION['fixtureVisits'] ?? 0) + 1;
    header('Content-Type: application/json');
    echo json_encode([
        'strict' => ini_get('session.use_strict_mode'),
        'cookie' => session_get_cookie_params(),
        'name' => session_name(),
        'idempotent' => $before === session_id(),
        'visits' => $_SESSION['fixtureVisits'],
        'display_errors' => ini_get('display_errors'),
        'log_errors' => ini_get('log_errors'),
    ]);
    exit;
}
if (in_array($path, ['/index.php', '/ajax.php', '/printSlip.php', '/populateDates.php', '/populateTextDB.php', '/populateWordforms.php', '/xqueryTest.php', '/lemmaEdit.php', '/_insertCitations.php'], true)) {
    $_SERVER['SCRIPT_NAME'] = $path;
    $_SERVER['SCRIPT_FILENAME'] = $root . $path;
    require $root . $path;
    exit;
}
http_response_code(404);
