<?php
/**
 * mailer.php — sends email via SMTP using PHPMailer.
 *
 * The Gmail address and App Password are NOT stored in this file any more.
 * Put them in mail_config.php (same folder), which defines:
 *   SMTP_USER, SMTP_PASS
 * Never paste the password into this file or share mail_config.php.
 *
 * Setup: composer require phpmailer/phpmailer (creates the vendor/ folder).
 */

require_once __DIR__ . '/vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Credentials come from mail_config.php, or from environment variables.
if (file_exists(__DIR__ . '/mail_config.php')) {
    require_once __DIR__ . '/mail_config.php';
}
if (!defined('SMTP_USER')) define('SMTP_USER', getenv('SMTP_USER') ?: '');
if (!defined('SMTP_PASS')) define('SMTP_PASS', getenv('SMTP_PASS') ?: '');

const SMTP_HOST = 'smtp.gmail.com';
const SMTP_PORT = 587;
const SMTP_FROM_NAME = 'Kallista Portal';

/**
 * Sends an email. Returns true on success, false on failure
 * ($errorMessage receives the details; log it, don't show it to visitors).
 */
function sendMail(string $to, string $subject, string $bodyHtml, string $bodyPlain, &$errorMessage = null): bool {
    if (SMTP_USER === '' || SMTP_PASS === '') {
        $errorMessage = 'Mail is not configured (missing SMTP_USER / SMTP_PASS).';
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;
        $mail->Timeout    = 10;

        $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $bodyHtml;
        $mail->AltBody = $bodyPlain;

        $mail->send();
        return true;
    } catch (Exception $e) {
        $errorMessage = $mail->ErrorInfo;
        return false;
    }
}