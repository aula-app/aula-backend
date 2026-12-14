<?php

require_once(__DIR__ . '/../../../config/base_config.php');
require_once(__DIR__ . '/../../functions.php');

global $baseHelperDir;
require_once($baseHelperDir . 'InstanceConfig.php');
require_once($baseHelperDir . 'Crypt.php');

global $baseClassDir;
require_once($baseClassDir . 'scheduler/CommandDispatcher.php');

class CommandSchedulerForInstance
{
  private $commandModelForInstance;
  private $commandDispatcherForInstance;
  private $code;

  public function __construct(protected InstanceConfig $instance, ?EmailBudget $emailBudget = null)
  {
    $db = new Database($instance);
    $crypt = new Crypt();
    $syslog = new Systemlog($db);
    $this->code = $instance->code;
    $this->commandModelForInstance = new Command($db, $crypt, $syslog);
    $this->commandDispatcherForInstance = new CommandDispatcher($db, $crypt, $syslog, $emailBudget);
  }

  public function dispatchAllDueCommands(): void
  {
    $dueCommands = $this->getDueCommands();
    if (!$dueCommands) {
      error_log("[{$this->code}] No due commands found. Skipping dispatch.");
    }
    $commands = array_filter($dueCommands);
    foreach ($commands as $command) {
      try {
        $this->commandDispatcherForInstance->dispatch($command);
        // trigger_error("[{$this->code}] Success dispatching command id={$command['id']}\n", E_USER_NOTICE);
      } catch (Throwable $exc) {
        error_log("[{$this->code}] ERROR Dispatching/Executing command ({$command['id']}): " . $exc->getMessage());
      }
    }
  }

  public function closeDb(): void
  {
    $this->commandDispatcherForInstance->closeDb();
  }

  /**
  * @return array|null either array of pending commands or null on error fetching the due commands
  **/
  protected function getDueCommands(): array|null
  {
    $dueCommandsResult = $this->commandModelForInstance->getDueCommands();
    if ($dueCommandsResult === null || $dueCommandsResult['error_code'] != 0) {
      error_log("[{$this->code}] ERROR Due commands: " . json_encode($dueCommandsResult));
      return null;
    }

    $commands = $dueCommandsResult['data'];
    // trigger_error("[{$this->code}] Due commands: " . array_reduce($commands, function ($acc, $cmd) {
    //   $acc .= "{'id':'{$cmd['id']}','cmd_id':'{$cmd['cmd_id']}'} ";
    //   return $acc;
    // }, "") . "\n", E_USER_NOTICE);
    return $commands;
  }
}

class CommandScheduler
{
  public function dispatchDueCommands(): void
  {
    $instances = InstanceConfig::findAll();
    $emailBudget = EmailBudget::fromConfig();
    foreach ($instances as $code => $instance) {
      try {
        $forInstance = new CommandSchedulerForInstance($instance, $emailBudget);
        $forInstance->dispatchAllDueCommands();
      } catch (Throwable $exc) {
        error_log("[{$code}] ERROR Dispatching all due commands for a single instance. " . $exc->getMessage());
      } finally {
        $forInstance?->closeDb();
      }
    }
  }
}
