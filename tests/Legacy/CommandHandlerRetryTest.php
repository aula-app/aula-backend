<?php

namespace Tests\Legacy;

use Illuminate\Support\Str;
use Tests\Concerns\CreatesTestTenant;
use Tests\TestCase;

class CommandHandlerRetryTest extends TestCase
{
    use CreatesTestTenant;

    private $db;
    private $command;
    private array $insertedIds = [];
    private string $testTag = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureTestTenantExists();
        $this->loadLegacyClasses();
        $this->initializeDependencies();
        $this->testTag = 'phpunit_retry_' . Str::random(16);
    }

    protected function tearDown(): void
    {
        if ($this->insertedIds) {
            $placeholders = implode(',', array_fill(0, count($this->insertedIds), '?'));
            $stmt = $this->db->prepareStatement(
                "DELETE FROM {$this->db->au_commands} WHERE id IN ({$placeholders})"
            );
            $stmt->execute($this->insertedIds);
        }
        parent::tearDown();
    }

    private function loadLegacyClasses(): void
    {
        global $allowed_include;
        $allowed_include = 1;

        $legacyBaseConfig = base_path('legacy/config/base_config.php');
        if (file_exists($legacyBaseConfig)) {
            require_once $legacyBaseConfig;
        }

        global $baseHelperDir, $baseClassDir;
        $baseHelperDir = base_path('legacy/src/classes/helpers/');
        $baseClassDir  = base_path('legacy/src/classes/');

        if (!class_exists('Memcached')) {
            eval('
                class Memcached {
                    private $data = [];
                    public function addServer($host, $port) { return true; }
                    public function get($key) { return $this->data[$key] ?? null; }
                    public function set($key, $value, $expiration = 0) { $this->data[$key] = $value; return true; }
                    public function delete($key) { unset($this->data[$key]); return true; }
                }
            ');
        }

        if (!class_exists('InstanceConfig', false)) {
            require_once base_path('legacy/src/classes/helpers/InstanceConfig.php');
        }
        if (!class_exists('Database', false)) {
            require_once base_path('legacy/src/classes/models/Database.php');
        }
        if (!class_exists('Converters', false)) {
            require_once base_path('legacy/src/classes/models/Converters.php');
        }
        if (!class_exists('Systemlog', false)) {
            require_once base_path('legacy/src/classes/models/Systemlog.php');
        }
        if (!class_exists('ResponseBuilder', false)) {
            require_once base_path('legacy/src/classes/helpers/ResponseBuilder.php');
        }
        if (!class_exists('Command', false)) {
            require_once base_path('legacy/src/classes/models/Command.php');
        }
        if (!class_exists('CommandHandler', false)) {
            require_once base_path('legacy/src/classes/usecases/commands/CommandHandler.php');
        }
    }

    private function initializeDependencies(): void
    {
        $instanceConfig = \InstanceConfig::createFromCode('TEST001');
        $this->db = new \Database($instanceConfig);
        $syslog = new \Systemlog($this->db);
        $this->command = new \Command($this->db, null, $syslog);
    }

    private function insertDueCommand(string $createdSql = 'NOW()'): int
    {
        $stmt = $this->db->prepareStatement(
            "INSERT INTO {$this->db->au_commands}
             (cmd_id, command, date_start, parameters, active, status, created, last_update, target_id, updater_id)
             VALUES (11, :command, NOW() - INTERVAL 1 MINUTE, '', 1, 0, {$createdSql}, NOW(), 0, 0)"
        );
        $stmt->execute([':command' => $this->testTag]);
        $id = (int) $this->db->lastInsertId();
        $this->insertedIds[] = $id;
        return $id;
    }

    private function fetchCommand(int $id): array
    {
        $stmt = $this->db->prepareStatement(
            "SELECT *, date_start > NOW() AS is_postponed, TIMESTAMPDIFF(SECOND, NOW(), date_start) AS postponed_by FROM {$this->db->au_commands} WHERE id = :id"
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function runHandlerReturning(int $id, int $errorCode): void
    {
        $handler = new class($this->db, null, new \Systemlog($this->db)) extends \CommandHandler {
            public int $errorCode = 0;

            protected function isValid(array $command): bool
            {
                return true;
            }

            protected function execute(array $command): mixed
            {
                return ['success' => $this->errorCode === 0, 'error_code' => $this->errorCode, 'error' => 'stub'];
            }
        };
        $handler->errorCode = $errorCode;
        $handler->executeSafe($this->fetchCommand($id));
    }

    public function test_retryable_failure_keeps_command_active_and_postpones_it(): void
    {
        $id = $this->insertDueCommand('NOW() - INTERVAL 10 MINUTE');

        $this->runHandlerReturning($id, \CommandHandler::RETRY);

        $command = $this->fetchCommand($id);
        $this->assertEquals(1, $command['active']);
        $this->assertEquals(\CommandStatus::EXECUTION_FAILURE->value, $command['status']);
        $this->assertEquals(1, $command['is_postponed']);
        $this->assertEqualsWithDelta(1200, $command['postponed_by'], 5, 'postponed by twice the age');
    }

    public function test_retryable_failure_gives_up_after_the_retry_window(): void
    {
        $id = $this->insertDueCommand('NOW() - INTERVAL 3 DAY');

        $this->runHandlerReturning($id, \CommandHandler::RETRY);

        $command = $this->fetchCommand($id);
        $this->assertEquals(0, $command['active']);
        $this->assertEquals(\CommandStatus::EXECUTION_FAILURE->value, $command['status']);
    }

    public function test_deferred_command_is_left_untouched(): void
    {
        $id = $this->insertDueCommand();

        $this->runHandlerReturning($id, \CommandHandler::DEFERRED);

        $command = $this->fetchCommand($id);
        $this->assertEquals(1, $command['active']);
        $this->assertEquals(\CommandStatus::NOT_RUN->value, $command['status']);
        $this->assertEquals(0, $command['is_postponed']);
    }

    public function test_permanent_failure_deactivates_the_command(): void
    {
        $id = $this->insertDueCommand();

        $this->runHandlerReturning($id, \CommandHandler::DROP);

        $command = $this->fetchCommand($id);
        $this->assertEquals(0, $command['active']);
        $this->assertEquals(\CommandStatus::EXECUTION_FAILURE->value, $command['status']);
    }
}
