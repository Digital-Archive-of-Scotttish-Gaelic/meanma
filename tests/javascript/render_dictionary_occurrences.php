<?php

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

$_GET = ['view' => 'corpus', 'id' => '0'];
$params = ['q' => 'craobh', 'mode' => 'head-form', 'text' => '_1,_2'];
if (($argv[1] ?? '') !== '') {
    $params['order'] = $argv[1];
}
require __DIR__ . '/../../views/xsearch-results.php';
