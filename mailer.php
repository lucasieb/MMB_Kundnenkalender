<?php
// mailer.php – zentraler SMTP-Mailer (neu aufgesetzt)

require __DIR__ . '/lib/PHPMailer/PHPMailer.php';
require __DIR__ . '/lib/PHPMailer/SMTP.php';
require __DIR__ . '/lib/PHPMailer/Exception.php';
require_once __DIR__ . '/lib/mail_sent_archive.php';

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

/** @var array<string,mixed> $MAIL_CONFIG */
$GLOBALS['MAIL_CONFIG'] = require __DIR__ . '/config.mail.php';
/** @var string $LAST_MAIL_ERROR */
$LAST_MAIL_ERROR = '';

/**
 * Liefert den letzten Mail-Fehlertext (für API-Antworten / Debug).
 */
function get_last_mail_error(): string
{
    global $LAST_MAIL_ERROR;
    return $LAST_MAIL_ERROR;
}

/**
 * Setzt den letzten Mail-Fehler zentral.
 */
function set_last_mail_error(string $message): void
{
    global $LAST_MAIL_ERROR;
    $LAST_MAIL_ERROR = trim($message);
}

/**
 * Prüft Pflichtfelder in der Mail-Konfiguration.
 * @return array<int,string>
 */
function validate_mail_config(array $config): array
{
    $required = ['host', 'port', 'encryption', 'username', 'password', 'from_email', 'from_name'];
    $missing = [];
    foreach ($required as $key) {
        if (!array_key_exists($key, $config) || trim((string)$config[$key]) === '') {
            $missing[] = $key;
        }
    }
    return $missing;
}

/**
 * Baut PHPMailer aus der zentralen Konfiguration.
 */
function build_mailer(): PHPMailer
{
    global $MAIL_CONFIG;

    $missing = validate_mail_config($MAIL_CONFIG);
    if (!empty($missing)) {
        throw new RuntimeException('Mail-Konfiguration unvollständig: ' . implode(', ', $missing));
    }

    $mailer = new PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host       = (string)$MAIL_CONFIG['host'];
    $mailer->Port       = (int)$MAIL_CONFIG['port'];
    $mailer->SMTPAuth   = true;
    $mailer->SMTPSecure = (string)$MAIL_CONFIG['encryption']; // tls oder ssl
    $mailer->Username   = (string)$MAIL_CONFIG['username'];
    $mailer->Password   = (string)$MAIL_CONFIG['password'];
    $mailer->Timeout    = 20;

    $mailer->CharSet  = 'UTF-8';
    $mailer->Encoding = 'base64';
    $mailer->isHTML(true);

    $mailer->setFrom((string)$MAIL_CONFIG['from_email'], (string)$MAIL_CONFIG['from_name']);
    if (!empty($MAIL_CONFIG['reply_to'])) {
        $mailer->addReplyTo((string)$MAIL_CONFIG['reply_to'], (string)$MAIL_CONFIG['from_name']);
    }

    return $mailer;
}

/**
 * Einfache Kompatibilitätsfunktion für bestehende Aufrufer.
 */
function mmb_failure_phase(): string {
    return $GLOBALS['MMB_MAIL_FAILURE'] ?? 'unknown';
}

function sendMail(string $to, string $subject, string $body, string $toName = '', ?string $html = null): bool
{
    set_last_mail_error('');
    $GLOBALS['MMB_MAIL_FAILURE']='setup';
    static $authFailed=false;
    if ($authFailed) {
        $GLOBALS['MMB_MAIL_FAILURE']='auth';
        set_last_mail_error('SMTP authentication failed');
        return false;
    }

    try {
        $mailer = build_mailer();
        $mailer->addAddress($to, $toName);
        $mailer->Subject = $subject;
        $mailer->Body    = nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        $mailer->Body = preg_replace('~https://firebrick-squirrel-568721\.hostingersite\.com/verify_booking_email\.php\?id=[0-9]+&amp;token=[a-f0-9]{64}~', '<a href="$0">E-Mail-Adresse bestätigen</a>', $mailer->Body);
        if ($html !== null) $mailer->Body = $html;
        $logo=__DIR__.'/assets/brand/mietmichbox-logo.png';
        $logoUrl='https://firebrick-squirrel-568721.hostingersite.com/assets/brand/mietmichbox-logo.png';
        if(str_contains($mailer->Body,$logoUrl)&&is_file($logo)){
            $mailer->addEmbeddedImage($logo,'mmb-brand-logo','mietmichbox-logo.png','base64','image/png');
            $mailer->Body=str_replace($logoUrl,'cid:mmb-brand-logo',$mailer->Body);
        }
        $mailer->AltBody = $body;
        // Establish TLS and authenticate before allowing any SMTP envelope or DATA.
        $GLOBALS['MMB_MAIL_FAILURE']='connect';
        if (!$mailer->smtpConnect($mailer->SMTPOptions)) return false;
        $GLOBALS['MMB_MAIL_FAILURE']='unknown';
        if (!$mailer->send()) return false;
        $GLOBALS['MMB_MAIL_FAILURE']='';
    } catch (Exception $e) {
        if (mmb_failure_phase()==='connect' && stripos($e->getMessage(),'authenticate')!==false) {
            $authFailed=true;
            $GLOBALS['MMB_MAIL_FAILURE']='auth';
        }
        $error = $e->getMessage();
        if (isset($mailer) && trim((string)$mailer->ErrorInfo) !== '') {
            $error = $mailer->ErrorInfo;
        }
        set_last_mail_error($error);
        error_log('Mail error phase=' . mmb_failure_phase());
        return false;
    } catch (Throwable $e) {
        set_last_mail_error($e->getMessage());
        error_log('Mail transport error phase=' . mmb_failure_phase());
        return false;
    }

    // SMTP already accepted the message. Archive failure must never trigger a re-send.
    try {
        global $MAIL_CONFIG;
        mmb_archive_sent_message($mailer->getSentMIMEMessage(), $MAIL_CONFIG);
    } catch (Throwable $e) {
        error_log('Sent archive unavailable; SMTP delivery succeeded.');
    }
    return true;
}
