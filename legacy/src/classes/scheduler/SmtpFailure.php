<?php

class SmtpFailure
{
  /**
   * A 4xx reply or a connection problem is temporary. Only a 5xx reply from the server is final.
   */
  public static function isTemporary(string $message): bool
  {
    return preg_match('/code: (\d)\d\d\b/', $message, $matches) !== 1 || $matches[1] !== '5';
  }
}
