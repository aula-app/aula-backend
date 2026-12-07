<?php

require_once(__DIR__ . '/../../../config/base_config.php'); // load base config with paths to classes etc.

require_once($baseHelperDir . 'Crypt.php');

function base64_url_encode($text): string
{
  return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($text));
}

function base64_url_decode($data) {
    $data = strtr($data, '-_', '+/');
    $mod4 = strlen($data) % 4;
    if ($mod4) {
        $data .= substr('====', $mod4);
    }
    return base64_decode($data);
}

class JWT
{
  private const REFRESH = ["success" => false, "error" => "refresh_token"];

  private $key;
  private $db;
  private $crypt;
  private $syslog;
  private $user;
  private $oauth_public_key_path;
  private $checked_payload = null;

  public function __construct($key, $db, $crypt, $syslog, $oauth_public_key_path = null)
  {
    $this->key = ($key);
    $this->db = $db;
    $this->crypt = $crypt;
    $this->syslog = $syslog;
    $this->user = new User($db, $crypt, $syslog);
    $this->oauth_public_key_path = $oauth_public_key_path ?? __DIR__ . '/../../../config/oauth-public.key';
  }

  public function gen_jwt($user): string
  {
    $header = [
      "alg" => "HS512",
      "typ" => "JWT"
    ];
    $header = base64_url_encode(json_encode($header));
    $payload = [
      "exp" => 0,
      "user_id" => $user["id"],
      "user_hash" => $user["hash_id"],
      "user_level" => $user["userlevel"],
      "roles" => json_decode($user["roles"]),
      "temp_pw" => $user["temp_pw"]
    ];

    $payload = base64_url_encode(json_encode($payload));
    $signature = base64_url_encode(hash_hmac('sha512', "$header.$payload", $this->key, true));
    $jwt = "$header.$payload.$signature";
    return $jwt;
  }

  public function check_jwt($ignore_refresh = false)
  {
    $this->checked_payload = null;

    $token = $this->bearer_token();
    if ($token === null) {
      return false;
    }

    $result = $this->check_token($token, $ignore_refresh);
    if ($result["success"]) {
      $this->checked_payload = json_decode(base64_url_decode(explode('.', $token)[1]));
    }

    return $result;
  }

  /**
   * $ignore_refresh accepts a token whose claims are outdated. Expiry and
   * revocation of a BE.v2 token are checked regardless.
   */
  public function check_token($token, $ignore_refresh = false)
  {
    $tokenParts = explode('.', (string) $token);
    if (count($tokenParts) !== 3) {
      return ["success" => false, "error" => "invalid_token"];
    }

    [$header_encoded, $payload_encoded, $signature_provided] = $tokenParts;
    $header = json_decode(base64_url_decode($header_encoded));
    $p = json_decode(base64_url_decode($payload_encoded));
    if (!is_object($header) || !is_object($p)) {
      return ["success" => false, "error" => "invalid_token"];
    }

    $data_signed = $header_encoded . "." . $payload_encoded;
    $alg = $header->alg ?? null;

    // determine signing algorithm based on JWT alg claim
    if ($alg === "HS512") {
      $signature = base64_url_encode(hash_hmac('sha512', $data_signed, $this->key, true));
      $valid_signature = hash_equals($signature, $signature_provided);
    } elseif ($alg === "RS256") {
      $valid_signature = $this->verifyRS256JWT($data_signed, $signature_provided);
    } else {
      return ["success" => false, "error" => "unsupported_signing_algorithm"];
    }

    if (!$valid_signature) {
      return ["success" => false, "error" => "invalid_signature"];
    }

    $user_hash = $p->user_hash ?? null;
    if (!is_string($user_hash) || $user_hash === '') {
      return ["success" => false, "error" => "user_not_found"];
    }

    // Check if user exists in database
    $userBaseData = $this->user->getUserBaseData($user_hash);
    if (!$userBaseData['success'] || !$userBaseData['data']) {
      return ["success" => false, "error" => "user_not_found"];
    }

    // Check if user is active
    if ($userBaseData['data']['status'] != 1) { // 1 = active status
      return ["success" => false, "error" => "user_not_active"];
    }

    if ($alg === "RS256") {
      return $this->check_oauth_token($p, $ignore_refresh);
    }

    if ($ignore_refresh) {
      return ["success" => true];
    }

    if ($this->user->checkRefresh($user_hash)) {
      return self::REFRESH;
    }

    return ["success" => true];
  }

  /**
   * State of a BE.v2 access token whose signature is already verified.
   * "refresh_token" tells the client to run the OAuth refresh grant.
   */
  private function check_oauth_token($p, $ignore_refresh)
  {
    if (!isset($p->exp) || !is_numeric($p->exp) || time() >= $p->exp) {
      return self::REFRESH;
    }

    if (!isset($p->jti) || !is_string($p->jti) || $this->is_oauth_token_revoked($p->jti)) {
      return self::REFRESH;
    }

    if (!$ignore_refresh && $this->are_oauth_claims_stale($p)) {
      return self::REFRESH;
    }

    return ["success" => true];
  }

  /**
   * A token without a row counts as revoked, as it does in BE.v2.
   */
  private function is_oauth_token_revoked($token_id)
  {
    try {
      $this->db->query('SELECT revoked FROM oauth_access_tokens WHERE id = :id');
      $this->db->bind(':id', $token_id);
      $tokens = $this->db->resultSet();
    } catch (Throwable $t) {
      error_log('Error occurred while reading oauth access token: ' . $t->getMessage());
      return true;
    }

    return !is_array($tokens) || count($tokens) < 1 || $tokens[0]['revoked'] != 0;
  }

  /**
   * Whether the claims model.php authorizes with differ from the user row.
   * Mirrors App\Auth\PassportJwtClaims\AulaClaims.
   */
  private function are_oauth_claims_stale($p)
  {
    try {
      $this->db->query('SELECT userlevel, roles, temp_pw FROM ' . $this->db->au_users_basedata . ' WHERE hash_id = :hash_id');
      $this->db->bind(':hash_id', $p->user_hash);
      $users = $this->db->resultSet();
    } catch (Throwable $t) {
      error_log('Error occurred while reading claims of user ' . $p->user_hash . ': ' . $t->getMessage());
      return true;
    }

    if (!is_array($users) || count($users) < 1) {
      return true;
    }

    $user = $users[0];

    return (int) $user['userlevel'] !== (int) ($p->user_level ?? -1)
      || json_decode($user['roles'] ?: '[]') != ($p->roles ?? [])
      || !empty($user['temp_pw']) !== (bool) ($p->temp_pw ?? false);
  }

  /**
   * Payload of the bearer token, or null unless check_jwt accepted it.
   */
  public function payload()
  {
    return $this->checked_payload;
  }

  /**
   * Whether the token was issued by BE.v2. Routing only, verifies nothing.
   */
  public function is_oauth_token($token)
  {
    $header = json_decode(base64_url_decode(explode('.', (string) $token)[0]));

    return is_object($header) && ($header->alg ?? null) === "RS256";
  }

  public function bearer_token()
  {
    $headers = apache_request_headers();
    $authHeader = $headers['authorization'] ?? $headers['Authorization'] ?? null;
    if (!is_string($authHeader)) {
      return null;
    }

    $matches = array();
    preg_match('/Bearer (.*)/', $authHeader, $matches);

    return $matches[1] ?? null;
  }

  function verifyRS256JWT($data_signed, $signature) {
    $signature = base64_url_decode($signature);

    $publicKey = @file_get_contents($this->oauth_public_key_path);
    if ($publicKey === false) {
        error_log('OAuth public key is not readable: ' . $this->oauth_public_key_path);
        return false;
    }

    $publicKeyResource = openssl_pkey_get_public($publicKey);
    if (!$publicKeyResource) {
        return false;
    }

    return openssl_verify($data_signed, $signature, $publicKeyResource, OPENSSL_ALGO_SHA256) === 1;
  }
}
