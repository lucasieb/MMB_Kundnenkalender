<?php
declare(strict_types=1);
require_once __DIR__.'/booking_mail.php';

// Store metadata only. Never persist email bodies, recipients, passwords or verification tokens here.
function mmb_install_dispatch(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS booking_mail_health (id INTEGER PRIMARY KEY, state VARCHAR(16) NOT NULL, checked_ts BIGINT NOT NULL)");
    $db->exec("INSERT INTO booking_mail_health (id,state,checked_ts) SELECT 1,'pending',0 WHERE NOT EXISTS (SELECT 1 FROM booking_mail_health WHERE id=1)");
    $id = $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT AUTO_INCREMENT PRIMARY KEY';
    $db->exec("CREATE TABLE IF NOT EXISTS booking_dispatch (
      id $id, booking_id BIGINT NOT NULL, kind VARCHAR(24) NOT NULL,
      snapshot CHAR(64) NOT NULL, state VARCHAR(16) NOT NULL,
      reason VARCHAR(20) NOT NULL, attempts INTEGER NOT NULL,
      created_ts BIGINT NOT NULL, updated_ts BIGINT NOT NULL, retry_ts BIGINT NULL
    )");
}

function mmb_snapshot(array $b): string {
    foreach (['customer_mail_sent_at','internal_mail_sent_at','email_verification_hash','email_verification_expires_at','email_verified_at'] as $key) unset($b[$key]);
    ksort($b);
    return hash('sha256',serialize($b));
}

function mmb_dispatch_row(PDO $db,int $id): ?array {
    $s=$db->prepare('SELECT * FROM bookings WHERE id=?');
    $s->execute([$id]);
    return $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

function mmb_dispatch_result(bool $sent, bool $queued=false): array {
    $r=['sent'=>$sent,'queued'=>$queued];
    if (!$sent) $r['error']=$queued?'E-Mail wartet auf einen erneuten Versandversuch.':'Versand nicht bestätigt. Bitte prüfen.';
    return $r;
}

function mmb_dispatch(PDO $db,array $b,string $kind,array $options=[],?int $retryId=null): array {
    $id=(int)$b['id'];
    $now=time();
    $event=$retryId;
    try {
        if (!$event) {
            $s=$db->prepare("INSERT INTO booking_dispatch (booking_id,kind,snapshot,state,reason,attempts,created_ts,updated_ts) VALUES (?,?,?,'sending','',1,?,?)");
            $s->execute([$id,$kind,mmb_snapshot($b),$now,$now]);
            $event=(int)$db->lastInsertId();
            // A newer request supersedes any outstanding automated attempt of this kind.
            $db->prepare("UPDATE booking_dispatch SET state='superseded',retry_ts=NULL WHERE booking_id=? AND kind=? AND id<? AND state='queued'")->execute([$id,$kind,$event]);
        }
    } catch (Throwable $e) {
        error_log("Dispatch journal unavailable for booking $id");
        $event=null;
    }
    $sent=false;
    $reason='setup';
    $standard=false;
    try {
        if (!empty($options['verification_url'])) $b['verification_url']=$options['verification_url'];
        $mail=mmb_booking_message($b,$kind,$options);
        $standard=empty($options['custom_message']) && empty($options['alternatives'])
            && (empty($options['custom_subject']) || $options['custom_subject']===mmb_booking_message($b,$kind)['subject']);
        if (!function_exists('sendMail')) require_once dirname(__DIR__).'/mailer.php';
        $internal=$kind==='internal';
        $sent=sendMail($internal?'info@mietmichbox.de':$b['customer_email'],$mail['subject'],$mail['text'],
            $internal?'MietMichBox Team':$b['customer_name'],$mail['html']);
        $reason=$sent?'':(function_exists('mmb_failure_phase')?mmb_failure_phase():'unknown');
    } catch (Throwable $e) {
        $reason='unknown';
    }

    $deferred=!$sent && in_array($reason,['auth','connect'],true) && in_array($kind,['reminder7','reminder3'],true);
    $queued=false;
    try {
        if ($event) {
            $s=$db->prepare('SELECT attempts,created_ts FROM booking_dispatch WHERE id=?');
            $s->execute([$event]);
            $job=$s->fetch(PDO::FETCH_ASSOC);
            $safe=!$sent && $standard && in_array($reason,['auth','connect'],true)
                && in_array($kind,['internal','submission','confirmed','updated','rejected','cancelled'],true)
                && $job && $job['attempts']<4 && $job['created_ts']+21600>$now;
            $state=$sent?'sent':($safe?'queued':'review');
            $delay=$reason==='auth'?3600:900;
            $db->prepare('UPDATE booking_dispatch SET state=?,reason=?,updated_ts=?,retry_ts=? WHERE id=?')
                ->execute([$state,$reason,time(),$safe?$now+$delay:null,$event]);
            $queued=$safe;
        }
        if ($sent || $reason==='auth') {
            $db->prepare("UPDATE booking_mail_health SET state=?,checked_ts=? WHERE id=1")->execute([$sent?'ok':'failed',time()]);
        }
        if ($sent && in_array($kind,['submission','internal'],true)) {
            $column=$kind==='submission'?'customer_mail_sent_at':'internal_mail_sent_at';
            $db->prepare("UPDATE bookings SET $column=? WHERE id=? AND customer_email=?")->execute([date('Y-m-d H:i:s'),$id,$b['customer_email']]);
        }
    } catch (Throwable $e) {
        error_log("Dispatch result storage failed for booking $id");
    }
    if (!$sent) error_log("Booking mail failed booking=$id kind=$kind phase=$reason");
    return mmb_dispatch_result($sent,$queued)+['deferred'=>$deferred];
}

/** Only processes new, explicitly queued failures. Never infer a send from missing old timestamps. */
function mmb_retry_due(PDO $db,int $now): array {
    $report=['retried'=>0,'accepted'=>0,'review'=>0];
    $db->prepare("UPDATE booking_dispatch SET state='review',reason='unknown' WHERE state='sending' AND updated_ts<?")->execute([$now-900]);
    $db->prepare("UPDATE booking_dispatch SET state='review',reason='expired',retry_ts=NULL WHERE state='queued' AND created_ts<=?")->execute([$now-21600]);
    $s=$db->prepare("SELECT * FROM booking_dispatch WHERE state='queued' AND retry_ts<=? ORDER BY id LIMIT 20");
    $s->execute([$now]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $job) {
        $claim=$db->prepare("UPDATE booking_dispatch SET state='sending',attempts=attempts+1,updated_ts=?,retry_ts=NULL WHERE id=? AND state='queued' AND retry_ts<=?");
        $claim->execute([$now,$job['id'],$now]);
        if (!$claim->rowCount()) continue;
        $kind=$job['kind'];
        $b=mmb_dispatch_row($db,(int)$job['booking_id']);
        $latest=$db->prepare("SELECT MAX(id) FROM booking_dispatch WHERE booking_id=? AND kind=?");
        $latest->execute([$job['booking_id'],$kind]);
        $valid=$b && $latest->fetchColumn()==$job['id'] && hash_equals($job['snapshot'],mmb_snapshot($b))
            && $b['start_date']>=date('Y-m-d',$now);
        if ($kind==='submission') $valid=$valid && $b['status']==='pending' && !$b['customer_mail_sent_at']
            && !$b['email_verified_at'] && $b['email_verification_hash'] && $b['email_verification_expires_at']>date('Y-m-d H:i:s',$now);
        if ($kind==='internal') $valid=$valid && !$b['internal_mail_sent_at'] && $b['status']==='pending';
        $options=[];
        if ($valid && $kind==='submission') {
            // Only rotate a token that provably never left the server.
            $token=bin2hex(random_bytes(32));
            $rotate=$db->prepare("UPDATE bookings SET email_verification_hash=? WHERE id=? AND email_verification_hash=? AND customer_mail_sent_at IS NULL AND email_verified_at IS NULL AND status='pending'");
            $rotate->execute([hash('sha256',$token),$b['id'],$b['email_verification_hash']]);
            $valid=$rotate->rowCount()===1;
            $options['verification_url']='https://firebrick-squirrel-568721.hostingersite.com/verify_booking_email.php?id='.$b['id'].'&token='.$token;
        }
        if (!$valid) {
            $db->prepare("UPDATE booking_dispatch SET state='review',reason='changed' WHERE id=?")->execute([$job['id']]);
            $report['review']++;
            continue;
        }
        $result=mmb_dispatch($db,$b,$kind,$options,(int)$job['id']);
        $report['retried']++;
        if ($result['sent']) $report['accepted']++;
        elseif (!$result['queued']) $report['review']++;
    }
    return $report;
}

function mmb_latest_dispatch(PDO $db): array {
    $rows=[];
    try {
        $q=$db->query("SELECT d.booking_id,d.kind,d.state,d.reason,d.attempts,d.updated_ts FROM booking_dispatch d JOIN (SELECT MAX(id) AS latest FROM booking_dispatch GROUP BY booking_id,kind) m ON m.latest=d.id");
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[$row['booking_id']][]=$row;
    } catch (Throwable $e) { error_log('Mail journal unavailable'); }
    return $rows;
}

function mmb_transport_health(PDO $db): array {
    try {
        $row=$db->query('SELECT state,checked_ts FROM booking_mail_health WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return $row ?: ['state'=>'pending'];
    } catch (Throwable $e) {return ['state'=>'unavailable'];}
}

/** One authenticated connection, no envelope or DATA. Rate limit concurrent cron/manual checks. */
function mmb_check_transport(PDO $db,int $now,?callable $probe=null): void {
    $claim=$db->prepare('UPDATE booking_mail_health SET checked_ts=? WHERE id=1 AND checked_ts<=?');
    $claim->execute([$now,$now-21600]);
    if (!$claim->rowCount()) return;
    try {
        if ($probe) $ok=$probe();
        else {
            require_once dirname(__DIR__).'/mailer.php';
            $mailer=build_mailer();
            try { $ok=$mailer->smtpConnect(); }
            finally { $mailer->smtpClose(); }
        }
    } catch (Throwable $e) { $ok=false; }
    $db->prepare('UPDATE booking_mail_health SET state=? WHERE id=1 AND checked_ts=?')->execute([$ok?'ok':'failed',$now]);
    if (!$ok) error_log('Booking SMTP health check failed');
}
