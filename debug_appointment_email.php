<?php
/**
 * debug_appointment_email.php
 *
 * Visit this once to diagnose why appointment notification / today-reminder
 * emails aren't being delivered, then DELETE it. Optional query string:
 *
 *   ?email=you@example.com   send a test email to a specific address
 *   ?reminders=1             force-run the today-reminder helper
 *
 * Example: https://alagapp.site/debug_appointment_email.php?email=you@example.com
 */

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require __DIR__ . '/db_connect.php';
require_once __DIR__ . '/smtp_mailer.php';

$checks = [];
$add = function (bool $ok, string $msg) use (&$checks) {
    $checks[] = [$ok ? '✅' : '❌', $msg];
};

// 1. Confirm helpers loaded
$add(function_exists('smtp_send_email'),                 'smtp_send_email() is available');
$add(function_exists('send_appointment_notification'),   'send_appointment_notification() is available');
$add(function_exists('send_appointment_today_reminders'),'send_appointment_today_reminders() is available');
$add(function_exists('_smtp_load_settings_from_db'),     '_smtp_load_settings_from_db() is available (real SMTP support)');

// 2. Pull SMTP settings from clinic_settings
$cfg = function_exists('_smtp_load_settings_from_db') ? _smtp_load_settings_from_db() : null;
if (!$cfg) {
    $add(false, 'SMTP credentials NOT configured in clinic_settings — emails will fall back to PHP mail(), which often does NOT deliver on shared hosting. Go to the Admin Settings page and fill in SMTP Host, Port, Username, AND Password.');
} else {
    $masked_user = preg_replace('/(.).+(@.+)/', '$1***$2', $cfg['username']);
    $add(true, "SMTP configured — host={$cfg['host']} port={$cfg['port']} encryption={$cfg['encryption']} username={$masked_user} password=" . (strlen($cfg['password']) > 0 ? '[set]' : '[EMPTY!]'));
}

// 3. Confirm clinic_settings rows exist
$row_check = @mysqli_query($conn,
    "SELECT setting_key, CHAR_LENGTH(setting_value) AS len FROM clinic_settings
     WHERE setting_key IN ('smtp_host','smtp_port','smtp_username','smtp_password','smtp_from_name')");
$settings_present = [];
if ($row_check) {
    while ($r = mysqli_fetch_assoc($row_check)) {
        $settings_present[$r['setting_key']] = (int) $r['len'];
    }
}
foreach (['smtp_host','smtp_port','smtp_username','smtp_password'] as $k) {
    if (!array_key_exists($k, $settings_present)) {
        $add(false, "clinic_settings row '$k' is MISSING — run database/migration_email_otp.sql or insert it manually.");
    } else {
        $add($settings_present[$k] > 0, "clinic_settings.$k length = " . $settings_present[$k] . ($settings_present[$k] === 0 ? ' (empty)' : ''));
    }
}

// 4. Count today's eligible appointments (for the "today reminder")
$today = date('Y-m-d');
$cnt_q = mysqli_prepare($conn,
    "SELECT COUNT(*) AS c FROM appointments
     WHERE appointment_date = ? AND status IN ('SCHEDULED','CONFIRMED')");
mysqli_stmt_bind_param($cnt_q, 's', $today);
mysqli_stmt_execute($cnt_q);
$cnt_row = mysqli_fetch_assoc(mysqli_stmt_get_result($cnt_q));
$add(true, "Appointments scheduled/confirmed for today ($today): " . ((int) $cnt_row['c']));

// 5. Count today's appointments already reminded
$rem_q = mysqli_prepare($conn,
    "SELECT COUNT(*) AS c FROM notifications
     WHERE type = 'REMINDER' AND related_type = 'appointment' AND DATE(created_at) = ?");
mysqli_stmt_bind_param($rem_q, 's', $today);
mysqli_stmt_execute($rem_q);
$rem_row = mysqli_fetch_assoc(mysqli_stmt_get_result($rem_q));
$add(true, "Today-reminder notifications already sent today: " . ((int) $rem_row['c']));

// 6. Send a test email to a user-specified address.
$test_email = trim($_GET['email'] ?? '');
if ($test_email !== '') {
    $subject = '[AlagApp Clinic] Email diagnostic — ' . date('H:i:s');
    $body    = '<p>This is a diagnostic email from <strong>debug_appointment_email.php</strong>.</p>'
             . '<p>If you received this, your SMTP path is working. Time: ' . htmlspecialchars(date('c')) . '</p>';
    $ok = smtp_send_email($test_email, 'Test User', $subject, $body, strip_tags($body));
    $add($ok, "Test email to $test_email — smtp_send_email() returned " . ($ok ? 'true' : 'false') . ($ok ? '' : ' (check PHP error log for SMTP details)'));
}

// 7. Optionally trigger the today reminder right now.
if (!empty($_GET['reminders'])) {
    $sent = send_appointment_today_reminders($conn);
    $add(true, "send_appointment_today_reminders() invoked manually — sent $sent reminder(s)");
}

// Output
header('Content-Type: text/html; charset=utf-8');
echo "<!doctype html><meta charset='utf-8'>";
echo "<title>Appointment email diagnostic</title>";
echo "<style>body{font:14px/1.5 system-ui,Arial,sans-serif;max-width:780px;margin:30px auto;padding:0 16px;color:#222}";
echo "h1{color:#d03664}.row{padding:6px 0;border-bottom:1px solid #eee}.s{display:inline-block;width:28px}</style>";
echo "<h1>Appointment email diagnostic</h1>";
echo "<p>Visit <code>?email=you@example.com</code> to send a test message, or <code>?reminders=1</code> to fire the today-reminder helper manually.</p>";
foreach ($checks as [$icon, $msg]) {
    echo "<div class='row'><span class='s'>$icon</span>" . htmlspecialchars($msg) . "</div>";
}
echo "<p style='margin-top:20px;color:#888'>Delete this file when you're done.</p>";
