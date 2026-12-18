<?php

class SmtpFailure
{
  /**
   * True only if pausing all email delivery attempts is necessary.
   */
  public static function isRateLimited(string $message): bool
  {
    return preg_match('/Max [0-9]+ messages per hour/', $message);

  }
  /**
   * True if the error is terminal (no pure retry would resolve the issue).
   *
   */
  public static function isTerminal(string $message): bool
  {
    return preg_match('/Domain not found/', $message);
  }
}
