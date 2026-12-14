<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../legacy/src/classes/scheduler/EmailBudget.php';
require_once __DIR__ . '/../../legacy/src/classes/scheduler/SmtpFailure.php';

class EmailBudgetTest extends TestCase
{
    private string $pauseFile;

    protected function setUp(): void
    {
        $this->pauseFile = sys_get_temp_dir() . '/aula-email-budget-test-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if (is_file($this->pauseFile)) {
            unlink($this->pauseFile);
        }
    }

    private function consumeAll(\EmailBudget $budget, bool $isBulk): int
    {
        $sent = 0;
        while ($sent < 100 && $budget->tryConsume($isBulk)) {
            $sent++;
        }
        return $sent;
    }

    public function test_bulk_mails_leave_the_reserve_for_password_resets(): void
    {
        $budget = new \EmailBudget(7, $this->pauseFile);

        $this->assertSame(7 - \EmailBudget::RESERVED_FOR_PASSWORD_RESET, $this->consumeAll($budget, true));
        $this->assertSame(\EmailBudget::RESERVED_FOR_PASSWORD_RESET, $this->consumeAll($budget, false));
        $this->assertFalse($budget->tryConsume(false));
    }

    public function test_password_resets_can_use_the_whole_allowance(): void
    {
        $budget = new \EmailBudget(7, $this->pauseFile);

        $this->assertSame(7, $this->consumeAll($budget, false));
        $this->assertFalse($budget->tryConsume(true));
    }

    public function test_pause_stops_this_run_and_the_following_runs(): void
    {
        $budget = new \EmailBudget(7, $this->pauseFile);

        $budget->pause();

        $this->assertFalse($budget->tryConsume(false));
        $this->assertFalse((new \EmailBudget(7, $this->pauseFile))->tryConsume(false));
    }

    public function test_sending_resumes_after_the_pause_is_over(): void
    {
        file_put_contents($this->pauseFile, (string) (time() - 1));

        $this->assertTrue((new \EmailBudget(7, $this->pauseFile))->tryConsume(true));
    }

    public function test_rate_limit_and_connection_failures_are_temporary(): void
    {
        $rateLimited = 'Failed to add recipient: a@example.org [SMTP: Invalid response code received from server (code: 450, response: 4.7.1 <a@example.org>: Recipient address rejected: Max 500 messages per hour)]';

        $this->assertTrue(\SmtpFailure::isTemporary($rateLimited));
        $this->assertTrue(\SmtpFailure::isTemporary('Failed to connect to smtp.example.org:587'));
    }

    public function test_permanent_rejection_is_not_temporary(): void
    {
        $rejected = 'Failed to add recipient: a@example.org [SMTP: Invalid response code received from server (code: 550, response: 5.1.1 User unknown)]';

        $this->assertFalse(\SmtpFailure::isTemporary($rejected));
    }
}
