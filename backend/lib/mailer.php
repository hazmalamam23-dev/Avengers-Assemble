<?php
declare(strict_types=1);

/**
 * Mail transport.
 *
 * "dev" writes the full message to backend/storage/mail/ and sends NOTHING.
 * The API must never say an email was sent when this transport is active.
 * "smtp" performs a minimal SMTP conversation and returns a real result.
 */
function aa_mail(string $to, string $subject, string $body): array
{
    $cfg = aa_config()['mail'];
    $from = (string) $cfg['from'];
    $transport = (string) ($cfg['transport'] ?? 'dev');
    $headers = "From: " . $from . "\r\n"
        . "Reply-To: " . $from . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n";

    if ($transport === 'dev') {
        $dir = dirname(__DIR__) . '/storage/mail';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $file = $dir . '/mail-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.eml';
        $message = "To: {$to}\r\nSubject: {$subject}\r\n{$headers}\r\n{$body}\r\n";
        $ok = @file_put_contents($file, $message, LOCK_EX) !== false;
        return ['sent' => false, 'transport' => 'dev', 'written' => $ok, 'file' => $ok ? $file : null];
    }

    if ($transport !== 'smtp' || empty($cfg['smtp_host'])) {
        return ['sent' => false, 'transport' => $transport, 'error' => 'SMTP is not configured.'];
    }

    $host = (string) $cfg['smtp_host'];
    $port = (int) $cfg['smtp_port'];
    $secure = strtolower((string) ($cfg['smtp_secure'] ?? 'tls'));
    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['sent' => false, 'transport' => 'smtp', 'error' => "Connection failed: {$errstr} ({$errno})"];
    }
    stream_set_timeout($fp, 15);
    $read = static function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return $out;
    };
    $cmd = static function (string $c) use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        return $read();
    };
    $banner = $read();
    if (!str_starts_with($banner, '220')) {
        fclose($fp);
        return ['sent' => false, 'transport' => 'smtp', 'error' => 'Bad SMTP banner.'];
    }
    $ehloHost = $_SERVER['SERVER_NAME'] ?? 'localhost';
    $cmd('EHLO ' . $ehloHost);
    if ($secure === 'tls') {
        $cmd('STARTTLS');
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return ['sent' => false, 'transport' => 'smtp', 'error' => 'TLS negotiation failed.'];
        }
        $cmd('EHLO ' . $ehloHost);
    }
    if (!empty($cfg['smtp_user'])) {
        $cmd('AUTH LOGIN');
        $cmd(base64_encode((string) $cfg['smtp_user']));
        $r = $cmd(base64_encode((string) $cfg['smtp_pass']));
        if (!str_starts_with($r, '235')) {
            fclose($fp);
            return ['sent' => false, 'transport' => 'smtp', 'error' => 'SMTP authentication failed.'];
        }
    }
    $cmd('MAIL FROM:<' . $from . '>');
    $r = $cmd('RCPT TO:<' . $to . '>');
    if (!str_starts_with($r, '250') && !str_starts_with($r, '251')) {
        fclose($fp);
        return ['sent' => false, 'transport' => 'smtp', 'error' => 'Recipient refused.'];
    }
    $cmd('DATA');
    $data = "From: {$from}\r\nTo: {$to}\r\nSubject: {$subject}\r\n{$headers}\r\n" . str_replace("\n.", "\n..", $body) . "\r\n.";
    $r = $cmd($data);
    $cmd('QUIT');
    fclose($fp);
    return str_starts_with($r, '250')
        ? ['sent' => true, 'transport' => 'smtp']
        : ['sent' => false, 'transport' => 'smtp', 'error' => 'Message rejected.'];
}
