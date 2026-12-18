<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\DatabaseTestCase;

/** SQL-stamped times (NOW(), CURRENT_TIMESTAMP) must follow the app time zone, not the database server's. */
final class TimeZoneTest extends DatabaseTestCase
{
    public function testDatabaseClockMatchesPhpClock(): void
    {
        $db = get_db();
        $dbNow = new \DateTimeImmutable((string) $db->query('SELECT NOW()')->fetchColumn(), new \DateTimeZone(get_app_timezone_name()));

        $this->assertLessThan(5, abs($dbNow->getTimestamp() - time()), 'NOW() should be the same wall-clock time PHP reports');
    }

    public function testEmailLogIsStampedInAppTime(): void
    {
        record_email_log('someone@example.com', 'Time zone check', 'sent');
        $sentAt = (string) get_db()->query("SELECT sent_at FROM email_logs WHERE subject = 'Time zone check' ORDER BY id DESC LIMIT 1")->fetchColumn();

        $logged = new \DateTimeImmutable($sentAt, new \DateTimeZone(get_app_timezone_name()));
        $this->assertLessThan(5, abs($logged->getTimestamp() - time()));
    }

    public function testFailedLoginAttemptIsRecordedWithItsMethod(): void
    {
        insert_login_attempt('tz-check@example.com', false, 'passkey');
        $row = get_db()->query("SELECT method, success, attempted_at FROM login_attempts WHERE username = 'tz-check@example.com' ORDER BY id DESC LIMIT 1")->fetch();

        $this->assertSame('passkey', $row['method']);
        $this->assertSame(0, (int) $row['success']);
        $at = new \DateTimeImmutable((string) $row['attempted_at'], new \DateTimeZone(get_app_timezone_name()));
        $this->assertLessThan(5, abs($at->getTimestamp() - time()));
    }
}
