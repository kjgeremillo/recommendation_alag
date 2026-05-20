<?php
/**
 * smtp_mailer.php
 * Email sender. Uses authenticated SMTP (raw socket, no external library)
 * when credentials are configured in clinic_settings; falls back to PHP's
 * mail() helper otherwise.
 *
 * USAGE:
 *   require_once __DIR__ . '/smtp_mailer.php';
 *   $ok = smtp_send_email($to, $toName, $subject, $htmlBody, $textBody);
 *
 * SMTP credentials are read from clinic_settings: smtp_host, smtp_port,
 * smtp_username, smtp_password, smtp_encryption (ssl|tls; auto-picked by
 * port when blank), and smtp_from_name. The global $conn (mysqli) from
 * db_connect.php must be in scope for DB lookup to work.
 *
 * The constants below are used only by the mail() fallback path.
 */

// ─── Edit these to match your sending mailbox ────────────────────────────────
if (!defined('SMTP_FROM_EMAIL')) {
    define('SMTP_FROM_EMAIL', 'thepeonyflower@alagapp.site');
}
if (!defined('SMTP_FROM_NAME')) {
    define('SMTP_FROM_NAME', 'AlagApp Clinic');
}
if (!defined('SMTP_REPLY_TO')) {
    define('SMTP_REPLY_TO', 'thepeonyflower@alagapp.site');
}
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Pull SMTP credentials out of the clinic_settings table. Returns null when
 * SMTP isn't fully configured (any required field empty) so the caller can
 * fall back to PHP's mail() helper.
 */
function _smtp_load_settings_from_db() {
    global $conn;
    if (!isset($conn) || !$conn || !($conn instanceof mysqli)) return null;

    $rows = @mysqli_query($conn,
        "SELECT setting_key, setting_value FROM clinic_settings
         WHERE setting_key IN ('smtp_host','smtp_port','smtp_username','smtp_password',
                               'smtp_encryption','smtp_from_name')");
    if (!$rows) return null;

    $cfg = [];
    while ($r = mysqli_fetch_assoc($rows)) {
        $cfg[$r['setting_key']] = $r['setting_value'];
    }

    if (empty($cfg['smtp_host']) || empty($cfg['smtp_username']) || empty($cfg['smtp_password'])) {
        return null;
    }

    $port = (int) ($cfg['smtp_port'] ?? 465);
    if ($port <= 0) $port = 465;

    // smtp_encryption is optional; default by port (465=SSL, 587=STARTTLS).
    $enc = strtolower(trim($cfg['smtp_encryption'] ?? ''));
    if ($enc === '') {
        $enc = ($port === 465) ? 'ssl' : 'tls';
    }

    return [
        'host'      => $cfg['smtp_host'],
        'port'      => $port,
        'username'  => $cfg['smtp_username'],
        'password'  => $cfg['smtp_password'],
        'encryption'=> $enc,
        'from_name' => $cfg['smtp_from_name'] ?? '',
    ];
}

/**
 * Read a single line from the SMTP socket, including multi-line continuations
 * (lines that start with "NNN-"). Returns the full reply text.
 */
function _smtp_read($fp) {
    $reply = '';
    while (($line = fgets($fp, 8192)) !== false) {
        $reply .= $line;
        // 4th char is "-" for continuation, " " for the final line.
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return $reply;
}

/**
 * Issue an SMTP command and assert the reply starts with the expected code.
 */
function _smtp_cmd($fp, $cmd, $expect) {
    fwrite($fp, $cmd . "\r\n");
    $reply = _smtp_read($fp);
    if (strncmp($reply, (string) $expect, strlen((string) $expect)) !== 0) {
        error_log("SMTP cmd failed [" . trim($cmd) . "] expected $expect got: " . trim($reply));
        return false;
    }
    return true;
}

/**
 * Send an email via raw SMTP (no PHPMailer dependency). Supports SSL (port 465)
 * and STARTTLS (port 587). Returns true on success, false on any error.
 */
function _smtp_send_via_socket(array $cfg, $toEmail, $subject, $headers, $htmlBody) {
    $host = $cfg['host'];
    $port = (int) $cfg['port'];
    $enc  = $cfg['encryption'];

    $remote = ($enc === 'ssl') ? 'ssl://' . $host : $host;
    $errno = 0; $errstr = '';
    $fp = @stream_socket_client($remote . ':' . $port, $errno, $errstr, 15,
        STREAM_CLIENT_CONNECT);
    if (!$fp) {
        error_log("SMTP connect failed to $remote:$port — $errstr ($errno)");
        return false;
    }
    stream_set_timeout($fp, 15);

    // Banner
    $banner = _smtp_read($fp);
    if (strncmp($banner, '220', 3) !== 0) {
        error_log('SMTP no 220 banner: ' . trim($banner));
        fclose($fp);
        return false;
    }

    $localHost = $_SERVER['SERVER_NAME'] ?? 'localhost';

    if (!_smtp_cmd($fp, "EHLO $localHost", '250')) { fclose($fp); return false; }

    if ($enc === 'tls') {
        if (!_smtp_cmd($fp, 'STARTTLS', '220')) { fclose($fp); return false; }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            error_log('SMTP STARTTLS handshake failed');
            fclose($fp);
            return false;
        }
        if (!_smtp_cmd($fp, "EHLO $localHost", '250')) { fclose($fp); return false; }
    }

    if (!_smtp_cmd($fp, 'AUTH LOGIN', '334'))                       { fclose($fp); return false; }
    if (!_smtp_cmd($fp, base64_encode($cfg['username']), '334'))    { fclose($fp); return false; }
    if (!_smtp_cmd($fp, base64_encode($cfg['password']), '235'))    { fclose($fp); return false; }

    if (!_smtp_cmd($fp, 'MAIL FROM:<' . $cfg['username'] . '>', '250')) { fclose($fp); return false; }
    if (!_smtp_cmd($fp, 'RCPT TO:<' . $toEmail . '>', '250'))           { fclose($fp); return false; }
    if (!_smtp_cmd($fp, 'DATA', '354'))                                 { fclose($fp); return false; }

    // RFC 5321 §4.5.2: lines starting with "." must be doubled.
    $body = preg_replace('/^\./m', '..', $htmlBody);
    $payload = "To: <$toEmail>\r\nSubject: $subject\r\n" . $headers . "\r\n" . $body . "\r\n.";
    if (!_smtp_cmd($fp, $payload, '250')) { fclose($fp); return false; }

    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return true;
}

/**
 * Send an email. Prefers real SMTP (using credentials from clinic_settings)
 * and falls back to PHP's mail() helper when SMTP is not configured.
 *
 * @param string $toEmail   Recipient email address
 * @param string $toName    Recipient display name
 * @param string $subject   Email subject
 * @param string $htmlBody  HTML email body
 * @param string $textBody  Plain-text fallback (kept for API compatibility)
 * @return bool             true on success, false on failure
 */
function smtp_send_email($toEmail, $toName, $subject, $htmlBody, $textBody = '') {
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        error_log("smtp_send_email(): invalid recipient email address: $toEmail");
        return false;
    }

    // Try real SMTP first using DB-stored credentials.
    $cfg = _smtp_load_settings_from_db();
    if ($cfg !== null) {
        $fromAddr = $cfg['username'];
        $fromName = $cfg['from_name'] !== '' ? $cfg['from_name']
                    : (getenv('SMTP_FROM_NAME') ?: SMTP_FROM_NAME);

        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject  = '=?UTF-8?B?' . base64_encode($subject)  . '?=';

        $headers  = "From: $encodedFromName <$fromAddr>\r\n";
        $headers .= "Reply-To: <$fromAddr>\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";
        $headers .= "Date: " . date('r') . "\r\n";
        $headers .= "Message-ID: <" . bin2hex(random_bytes(8)) . '@' . ($_SERVER['SERVER_NAME'] ?? 'alagapp.site') . ">\r\n";
        $headers .= "X-Mailer: AlagApp/SMTP\r\n";

        if (_smtp_send_via_socket($cfg, $toEmail, $encodedSubject, $headers, $htmlBody)) {
            return true;
        }
        error_log("SMTP send failed for $toEmail, falling back to mail().");
    }

    // Fallback: PHP's mail() (used when SMTP isn't configured, or SMTP fails).
    $from     = getenv('SMTP_FROM_EMAIL') ?: SMTP_FROM_EMAIL;
    $fromName = getenv('SMTP_FROM_NAME')  ?: SMTP_FROM_NAME;
    $replyTo  = getenv('SMTP_REPLY_TO')   ?: SMTP_REPLY_TO;

    $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
    $encodedSubject  = '=?UTF-8?B?' . base64_encode($subject)  . '?=';

    $headers  = "From: $encodedFromName <$from>\r\n";
    $headers .= "Reply-To: <$replyTo>\r\n";
    $headers .= "Return-Path: <$from>\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
    $headers .= "Content-Transfer-Encoding: 8bit\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion() . "\r\n";

    $sent = @mail($toEmail, $encodedSubject, $htmlBody, $headers, '-f' . $from);

    if (!$sent) {
        $err = error_get_last();
        error_log('mail() failed to send to ' . $toEmail . ($err ? ' — ' . $err['message'] : ''));
    }

    return (bool) $sent;
}

/**
 * Convenience wrapper — sends an OTP email in AlagApp's branded template.
 *
 * @param string $toEmail
 * @param string $toName
 * @param string $otp     6-digit code
 * @return bool
 */
function send_otp_email_smtp($toEmail, $toName, $otp) {
    $subject = 'Your AlagApp Clinic verification code';

    $html = '
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#fdf2f8;font-family:Arial,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#fdf2f8;padding:40px 0;">
    <tr><td align="center">
      <table width="520" cellpadding="0" cellspacing="0"
             style="background:#fff;border-radius:12px;border:1px solid #f0c3d4;overflow:hidden;">
        <!-- Header -->
        <tr>
          <td style="background:linear-gradient(135deg,#d03664,#ff7aa3);padding:28px 32px;">
            <h1 style="margin:0;color:#fff;font-size:24px;font-weight:700;">AlagApp Clinic</h1>
            <p style="margin:6px 0 0;color:#ffe0ee;font-size:14px;">Email Verification</p>
          </td>
        </tr>
        <!-- Body -->
        <tr>
          <td style="padding:32px;">
            <p style="margin:0 0 16px;color:#333;font-size:16px;">Hi ' . htmlspecialchars($toName, ENT_QUOTES) . ',</p>
            <p style="margin:0 0 24px;color:#555;font-size:15px;line-height:1.6;">
              Use the 6-digit code below to verify your email address and finish creating your account.
              This code expires in <strong>10 minutes</strong>.
            </p>
            <!-- OTP Box -->
            <div style="background:#fff0f7;border:2px dashed #f0c3d4;border-radius:12px;
                        text-align:center;padding:24px 16px;margin-bottom:24px;">
              <div style="font-size:42px;font-weight:700;letter-spacing:12px;color:#d03664;
                          font-family:\'Courier New\',monospace;">' . htmlspecialchars($otp) . '</div>
            </div>
            <p style="margin:0 0 8px;color:#888;font-size:13px;">
              ⏱ This code will expire in 10 minutes.
            </p>
            <p style="margin:0;color:#aaa;font-size:12px;">
              If you did not request this, you can safely ignore this email.
            </p>
          </td>
        </tr>
        <!-- Footer -->
        <tr>
          <td style="background:#fdf2f8;padding:16px 32px;border-top:1px solid #f5d0e0;">
            <p style="margin:0;color:#bbb;font-size:11px;text-align:center;">
              © ' . date('Y') . ' AlagApp Clinic &nbsp;|&nbsp; alagapp.site
            </p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>';

    $text = "Your AlagApp Clinic verification code: $otp\nThis code expires in 10 minutes.\nIf you did not request this, ignore this email.";

    return smtp_send_email($toEmail, $toName, $subject, $html, $text);
}

/**
 * Send a generic AlagApp Clinic notification email (booking confirmations,
 * appointment approved/rejected, account updates, etc.).
 *
 * @param string $toEmail   Recipient email address
 * @param string $toName    Recipient display name
 * @param string $subject   Email subject line
 * @param string $heading   Short heading rendered inside the email body
 * @param string $bodyHtml  Main HTML body (already escaped where needed)
 * @param array  $details   Optional list of key => value rows to render in a small table
 * @return bool
 */
function send_notification_email($toEmail, $toName, $subject, $heading, $bodyHtml, array $details = []) {
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $detailRows = '';
    foreach ($details as $label => $value) {
        if ($value === null || $value === '') continue;
        $detailRows .=
            '<tr>'
                . '<td style="padding:6px 12px 6px 0;color:#777;font-size:13px;">' . htmlspecialchars((string) $label) . '</td>'
                . '<td style="padding:6px 0;color:#222;font-size:14px;">' . htmlspecialchars((string) $value) . '</td>'
            . '</tr>';
    }

    $detailsTable = $detailRows !== ''
        ? '<table cellpadding="0" cellspacing="0" style="margin:16px 0 0;width:100%;border-top:1px solid #f5d0e0;">' . $detailRows . '</table>'
        : '';

    $html = '
<!DOCTYPE html>
<html><head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#fdf2f8;font-family:Arial,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#fdf2f8;padding:40px 0;">
    <tr><td align="center">
      <table width="560" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:12px;border:1px solid #f0c3d4;overflow:hidden;">
        <tr><td style="background:linear-gradient(135deg,#d03664,#ff7aa3);padding:22px 28px;">
          <h1 style="margin:0;color:#fff;font-size:20px;font-weight:700;">AlagApp Clinic</h1>
        </td></tr>
        <tr><td style="padding:24px 28px;">
          <p style="margin:0 0 8px;color:#333;font-size:15px;">Hi ' . htmlspecialchars($toName ?: 'there', ENT_QUOTES) . ',</p>
          <h2 style="margin:0 0 12px;color:#d03664;font-size:18px;">' . htmlspecialchars($heading, ENT_QUOTES) . '</h2>
          <div style="color:#444;font-size:14px;line-height:1.55;">' . $bodyHtml . '</div>
          ' . $detailsTable . '
        </td></tr>
        <tr><td style="background:#fdf2f8;padding:14px 28px;border-top:1px solid #f5d0e0;">
          <p style="margin:0;color:#bbb;font-size:11px;text-align:center;">© ' . date('Y') . ' AlagApp Clinic &nbsp;|&nbsp; alagapp.site</p>
          <p style="margin:4px 0 0;color:#bbb;font-size:10px;text-align:center;">This is an automated message — please do not reply.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body></html>';

    $text = $heading . "\n\n" . trim(strip_tags($bodyHtml));
    foreach ($details as $label => $value) {
        if ($value === null || $value === '') continue;
        $text .= "\n" . $label . ': ' . $value;
    }

    return smtp_send_email($toEmail, $toName, $subject, $html, $text);
}
