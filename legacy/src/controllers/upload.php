<?php

require_once(__DIR__ . '/../../config/base_config.php');
global $baseHelperDir;
require_once($baseHelperDir . 'InstanceConfig.php');
if (($instance = InstanceConfig::createFromRequestOrEchoBadRequest()) === null) {
  return;
}

require('../functions.php');
require_once($baseHelperDir . 'Crypt.php');
require_once($baseHelperDir . 'JWT.php');

$db = new Database($instance);
$crypt = new Crypt();
$syslog = new Systemlog($db);
$jwt = new JWT($instance->jwt_key, $db, $crypt, $syslog);

global $filesDir;
$instanceDir = $filesDir . '/' . $instance->code;
$media = new Media($db, $crypt, $syslog, $instanceDir);

$check_jwt = $jwt->check_jwt();

header('Content-Type: application/json; charset=utf-8');

if (!!$check_jwt && $check_jwt["success"]) {
  $file_type = $_POST['fileType'];

  try {
    if (
      !isset($_FILES['file']['error']) ||
      is_array($_FILES['file']['error'])
    ) {
      throw new RuntimeException('Invalid parameters.');
    }


    // Check $_FILES['upfile']['error'] value.
    switch ($_FILES['file']['error']) {
      case UPLOAD_ERR_OK:
        break;
      case UPLOAD_ERR_NO_FILE:
        throw new RuntimeException('No file sent.');
      case UPLOAD_ERR_INI_SIZE:
      case UPLOAD_ERR_FORM_SIZE:
        throw new RuntimeException('Exceeded filesize limit.');
      default:
        throw new RuntimeException('Unknown errors.');
    }

    // You should also check filesize here.
    if ($_FILES['file']['size'] > 10000000) {
      throw new RuntimeException('Exceeded filesize limit.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    if (
      false === $ext = array_search(
        $finfo->file($_FILES['file']['tmp_name']),
        array(
          'jpg' => 'image/jpeg',
          'png' => 'image/png',
          'gif' => 'image/gif',
        ),
        true
      )
    ) {
      throw new RuntimeException('Invalid file format.');
    }

    if (!file_exists($instanceDir)) {
      mkdir($instanceDir, permissions: 0770);
    }

    $random_part = bin2hex(random_bytes(8)) . number_format(microtime(true), 0, '', '');
    $file_name = sha1_file($_FILES['file']['tmp_name']) . $random_part . "." . $ext;
    $file_path = sprintf($instanceDir . '/%s', $file_name);
    if (
      !move_uploaded_file(
        $_FILES['file']['tmp_name'],
        $file_path
      )
    ) {
      throw new RuntimeException('Failed to move uploaded file.');
    } else {
      $jwt_payload = $jwt->payload();
      $user_id = $jwt_payload->user_id;

      $inserted_media = $media->addMedia($file_type, $file_path, 1, 0, $file_name, 1, $user_id);
    }

    echo json_encode(["success" => true, "status" => "File is uploaded successfully.", "data" => $file_name]);
  } catch (RuntimeException $e) {
    echo $e->getMessage();
  }
} else {
  http_response_code(401);
  echo json_encode(['success' => false, 'error' => $check_jwt ? $check_jwt["error"] : 'JWT token is invalid']);
}
