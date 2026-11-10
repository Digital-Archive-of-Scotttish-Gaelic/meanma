<?php
namespace controllers;

require_once __DIR__ . '/includes/applicationBootstrap.php';
require_once "includes/securityBootstrap.php";

$controller = new slipprint();
$controller->run("writePDF");


