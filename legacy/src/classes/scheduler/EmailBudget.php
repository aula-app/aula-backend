<?php

/**
 * Send allowance for one cron run, shared by all instances.
 * Keeps part of the allowance for password reset mails and honours a pause set after the provider refused a mail.
 */
class EmailBudget
{
  public const DEFAULT_MAX_PER_RUN = 7;
  public const RESERVED_FOR_PASSWORD_RESET = 2;
  public const PAUSE_SECONDS = 900;

  private int $remaining;
  private int $remainingBulk;

  public function __construct(int $maxPerRun, private string $pauseFile)
  {
    $maxPerRun = max(0, $maxPerRun);
    $paused = $this->isPaused();
    $this->remaining = $paused ? 0 : $maxPerRun;
    $this->remainingBulk = $paused ? 0 : max(0, $maxPerRun - self::RESERVED_FOR_PASSWORD_RESET);
  }

  public static function fromConfig(): EmailBudget
  {
    global $email_max_per_run;
    $maxPerRun = isset($email_max_per_run) ? intval($email_max_per_run) : self::DEFAULT_MAX_PER_RUN;
    return new EmailBudget($maxPerRun, sys_get_temp_dir() . '/aula-email-paused-until');
  }

  /**
   * @param bool $isBulk true for mails created in bulk (account creation), false for password resets
   */
  public function tryConsume(bool $isBulk): bool
  {
    if ($this->remaining <= 0 || ($isBulk && $this->remainingBulk <= 0)) {
      return false;
    }
    $this->remaining--;
    if ($isBulk) {
      $this->remainingBulk--;
    }
    return true;
  }

  /**
   * Stops sending for the rest of this run and for the following runs until the pause is over.
   */
  public function pause(): void
  {
    $this->remaining = 0;
    $this->remainingBulk = 0;
    if (@file_put_contents($this->pauseFile, (string) (time() + self::PAUSE_SECONDS)) === false) {
      error_log("Could not write email pause file {$this->pauseFile}");
    }
  }

  private function isPaused(): bool
  {
    if (!is_file($this->pauseFile)) {
      return false;
    }
    $pausedUntil = file_get_contents($this->pauseFile);
    return $pausedUntil !== false && intval($pausedUntil) > time();
  }
}
