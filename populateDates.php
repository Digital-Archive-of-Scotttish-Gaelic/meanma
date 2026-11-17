<?php

require_once __DIR__ . '/includes/applicationBootstrap.php';
require_once "includes/securityBootstrap.php";

models\security::requireStateChangingRequest();

if (!models\users::checkSuperuserAuth()) {
	die ("not authorised");
}

http_response_code(409);
exit('Automatic date inheritance is disabled. Set dates on each text record.');
