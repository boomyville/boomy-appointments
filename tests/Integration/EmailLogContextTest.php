<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\DatabaseTestCase;
use Tests\Support\TestDatabase;

/** Email log rows about an appointment carry the customer name and the appointment time. */
final class EmailLogContextTest extends DatabaseTestCase
{
    public function testLogRowHasCustomerNameAndAppointmentTime(): void
    {
        $customer = TestDatabase::customer('Mark Smith', 'mark@example.com');
        $appointment = create_appointment($customer, TestDatabase::provider(), TestDatabase::appointmentType(30), '2030-01-07 10:00:00');
        $this->assertIsArray($appointment);

        // Mail is not configured in tests, so this is logged as a failure, which still records the context.
        send_email('mark@example.com', 'Context check', '<p>x</p>', 'x', email_log_context($appointment));

        $row = get_db()->query("SELECT customer_name, appointment_time FROM email_logs WHERE subject = 'Context check' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertSame('Mark Smith', $row['customer_name']);
        $this->assertSame('2030-01-07 10:00:00', $row['appointment_time']);
    }

    public function testEmailsNotAboutAnAppointmentLeaveTheColumnsEmpty(): void
    {
        send_email('someone@example.com', 'No context', '<p>x</p>', 'x');

        $row = get_db()->query("SELECT customer_name, appointment_time FROM email_logs WHERE subject = 'No context' ORDER BY id DESC LIMIT 1")->fetch();
        $this->assertNull($row['customer_name']);
        $this->assertNull($row['appointment_time']);
    }
}
