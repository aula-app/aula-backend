<?php

require_once(__DIR__ . '/../../../../config/base_config.php');
require_once "Mail.php";

class SendEmailHandler extends CommandHandler
{
  protected $smtp;
  protected ?EmailBudget $budget = null;

  public static function createWith($db, $crypt, $syslog, ?EmailBudget $budget = null): SendEmailHandler
  {
    global $email_host;
    global $email_port;
    global $email_username;
    global $email_password;
    $smtpParams = array(
      'host' => $email_host,
      'port' => $email_port,
      'auth' => true,
      'username' => $email_username,
      'password' => $email_password
    );

    $instance = new SendEmailHandler($db, $crypt, $syslog);
    $instance->smtp = Mail::factory('smtp', $smtpParams);
    $instance->budget = $budget;
    return $instance;
  }

  protected function execute(array $command): mixed
  {
    $content = "text/html; charset=utf-8";
    $mime = "1.0";
    global $email_from;
    global $email_address;
    global $email_creation_subject;
    global $email_creation_body;
    global $email_forgot_password_subject;
    global $email_forgot_password_body;
    [
      $emailType,
      $email,
      $realname,
      $username,
      $secret
    ] = explode(";", $command['parameters']);

    if ($this->budget !== null && !$this->budget->tryConsume($emailType === "userCreated")) {
      return ['success' => false, 'error_code' => self::DEFERRED, 'error' => 'No email budget left in this run'];
    }

    switch ($emailType) {
      case "userCreated":
        $email_subject = $email_creation_subject;
        $email_body = $email_creation_body;
        break;
      case "userForgotPassword":
        $email_subject = $email_forgot_password_subject;
        $email_body = $email_forgot_password_body;
        break;
    }

    // gethostname() for cli
    $server_name = $_SERVER['SERVER_NAME'] ?? gethostname();

    $headers = array(
      'From' => $email_from,
      'To' => $email,
      'Subject' => $email_subject,
      'Reply-To' => $email_address,
      'MIME-Version' => $mime,
      'Content-type' => $content,
      'Message-Id' => time() . '-' . md5($email_from . $email) . '@' . $server_name,
      'Date' => date('r')
    );

    $email_body = str_replace("<SECRET_KEY>", $secret, $email_body);
    $email_body = str_replace("<NAME>", $realname, $email_body);
    $email_body = str_replace("<USERNAME>", $username, $email_body);
    $email_body = str_replace("<CODE>", $this->db->code, $email_body);

    $mail = $this->smtp->send($email, $headers, $email_body);
    if (PEAR::isError($mail)) {
      $errorMessage = $mail->getMessage();
      error_log("[{$this->db->code}] sendEmail command {$command['id']} failed: {$errorMessage}");

      if (SmtpFailure::isTemporary($errorMessage)) {
        $this->budget?->pause();
      }

      $isRetryable = $this->isRetryable($errorMessage);
      return (new ResponseBuilder())->error($isRetryable ? self::RETRY : self::DROP, $errorMessage);
    }

    return (new ResponseBuilder())->success(true);
  }

  private function isRetryable(string $errorMessage): bool
  {
    // rate limit: retry, whatever code the server uses for it
    if (preg_match('/Max [0-9]+ messages per hour/', $errorMessage)) {
      return true;
    }
    // the error is terminal (not retryable)
    if (preg_match('/Domain not found/', $errorMessage)) {
      return false;
    }
    // anything unknown, better retry than risk the delivery
    return true;
  }

  protected function isValid(array $command): bool
  {
    $parts = explode(";", $command['parameters'] ?? '');
    if (count($parts) !== 5) {
      return false;
    }
    [$emailType, $email, , $username, $secret] = $parts;
    return
      in_array($emailType, ['userCreated', 'userForgotPassword'], true) &&
      filter_var($email, FILTER_VALIDATE_EMAIL) !== false &&
      (bool) preg_match('/^[0-9a-f]+$/', $secret) &&
      strlen($username) > 0;
  }
}
