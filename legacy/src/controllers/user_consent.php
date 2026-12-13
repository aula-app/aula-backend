<?php

require_once(__DIR__ . '/../../config/base_config.php'); // load base config with paths to classes etc.
global $baseHelperDir;
require_once($baseHelperDir . 'InstanceConfig.php');
if (($instance = InstanceConfig::createFromRequestOrEchoBadRequest()) === null) {
  return;
}

require('../functions.php'); // include Class autoloader (models)
require_once($baseHelperDir . 'JWT.php');
require_once($baseHelperDir . 'Crypt.php');

$db = new Database($instance);
$crypt = new Crypt();
$syslog = new Systemlog($db);
$user = new User($db, $crypt, $syslog);
$jwt = new JWT($instance->jwt_key, $db, $crypt, $syslog);

// Consents do not depend on the claims, and the frontend calls this without
// its refresh handling.
$check_jwt = $jwt->check_jwt(true);
if (!!$check_jwt && $check_jwt["success"]) {
  $payload = $jwt->payload();
  $givenconsents = $user->checkHasUserGivenConsentsForUsage($payload->user_id);
  echo json_encode($givenconsents);
} else {
  http_response_code(401);
  echo json_encode(['success' => false, 'error' => $check_jwt ? $check_jwt["error"] : 'JWT token is invalid']);
}
