<?php
/**
 * send_today_reminders.php
 *
 * Sends "your appointment is today" notifications + emails to parents whose
 * children have an appointment scheduled for today. Designed to be invoked
 * by cron, e.g. once an hour in the morning:
 *
 *     0 7,8,9 * * *  /usr/bin/php /path/to/send_today_reminders.php
 *
 * Safe to run multiple times per day — the underlying helper is idempotent
 * (skips appointments that already received a REMINDER notification today).
 */

require __DIR__ . '/db_connect.php';
require_once __DIR__ . '/smtp_mailer.php';

$sent = send_appointment_today_reminders($conn);
echo "Sent $sent today-reminder(s).\n";
