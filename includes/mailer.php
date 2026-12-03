<?php
/**
 * ارسال ایمیل با SMTP (با تأیید گواهی TLS)
 */

function sendMail($to, $subject, $body, $isHtml = true) {
    global $pdo;

    $enabled = getSetting('smtp_enabled', '0') === '1';
    $fromEmail = getSetting('smtp_from_email', '') ?: getSetting('admin_email', 'noreply@localhost');
    $fromName  = getSetting('smtp_from_name', siteName());

    if ($enabled) {
        return sendMailSMTP($to, $subject, $body, $fromEmail, $fromName, $isHtml);
    }

    // fallback به mail()
    $headers = [];
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = $isHtml ? 'Content-type: text/html; charset=utf-8' : 'Content-type: text/plain; charset=utf-8';
    $headers[] = 'From: ' . ($fromName ? "$fromName <$fromEmail>" : $fromEmail);
    $headers[] = 'Reply-To: ' . $fromEmail;
    $headers[] = 'X-Mailer: PHP/' . phpversion();

    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers));
}

function sendMailSMTP($to, $subject, $body, $fromEmail, $fromName, $isHtml = true) {
    $host   = getSetting('smtp_host', '');
    $port   = (int)getSetting('smtp_port', 587);
    $user   = getSetting('smtp_user', '');
    $pass   = getSetting('smtp_pass', '');
    $secure = getSetting('smtp_secure', 'tls');

    if (!$host || !$user) {
        error_log('SMTP: host or user not configured');
        return false;
    }

    // ─── جلوگیری از Header Injection
    if (preg_match('/[\r\n]/', $to . $subject . $fromEmail . $fromName)) {
        error_log('SMTP: header injection attempt blocked');
        return false;
    }

    // ─── اعتبارسنجی ایمیل‌ها
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        error_log('SMTP: invalid email address');
        return false;
    }

    try {
        // ─── اتصال امن با تأیید گواهی
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
                'peer_name'         => $host,
            ]
        ]);

        $scheme = ($secure === 'ssl') ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            $scheme . $host . ':' . $port,
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!$socket) {
            error_log("SMTP: connection failed to $host:$port — $errstr ($errno)");
            return false;
        }

        stream_set_timeout($socket, 15);

        // ─── helper: خواندن پاسخ SMTP
        $read = function() use ($socket) {
            $data = '';
            while ($line = fgets($socket, 1024)) {
                $data .= $line;
                if (strlen($line) >= 4 && $line[3] === ' ') break;
            }
            return $data;
        };

        // ─── helper: ارسال دستور
        $write = function($cmd) use ($socket) {
            fwrite($socket, $cmd . "\r\n");
        };

        // ─── helper: بررسی کد پاسخ
        $expect = function($response, $code) {
            return strpos($response, (string)$code) === 0;
        };

        // ─── banner
        $resp = $read();
        if (!$expect($resp, 220)) {
            error_log("SMTP: bad banner: $resp");
            fclose($socket);
            return false;
        }

        // ─── EHLO
        $helo = $_SERVER['SERVER_NAME'] ?? 'localhost';
        $write('EHLO ' . $helo);
        $resp = $read();
        if (!$expect($resp, 250)) {
            error_log("SMTP: EHLO failed: $resp");
            fclose($socket);
            return false;
        }

        // ─── STARTTLS
        if ($secure === 'tls') {
            $write('STARTTLS');
            $resp = $read();
            if (!$expect($resp, 220)) {
                error_log("SMTP: STARTTLS refused: $resp");
                fclose($socket);
                return false;
            }

            $crypto = stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$crypto) {
                error_log("SMTP: TLS handshake failed");
                fclose($socket);
                return false;
            }

            // EHLO دوباره بعد از TLS
            $write('EHLO ' . $helo);
            $resp = $read();
            if (!$expect($resp, 250)) {
                error_log("SMTP: EHLO after TLS failed: $resp");
                fclose($socket);
                return false;
            }
        }

        // ─── AUTH LOGIN
        $write('AUTH LOGIN');
        $resp = $read();
        if (!$expect($resp, 334)) {
            error_log("SMTP: AUTH LOGIN refused: $resp");
            fclose($socket);
            return false;
        }

        $write(base64_encode($user));
        $resp = $read();
        if (!$expect($resp, 334)) {
            error_log("SMTP: username rejected: $resp");
            fclose($socket);
            return false;
        }

        $write(base64_encode($pass));
        $resp = $read();
        if (!$expect($resp, 235)) {
            error_log("SMTP: authentication failed: $resp");
            fclose($socket);
            return false;
        }

        // ─── MAIL FROM
        $write("MAIL FROM:<$fromEmail>");
        $resp = $read();
        if (!$expect($resp, 250)) {
            error_log("SMTP: MAIL FROM rejected: $resp");
            fclose($socket);
            return false;
        }

        // ─── RCPT TO
        $write("RCPT TO:<$to>");
        $resp = $read();
        if (!$expect($resp, 250) && !$expect($resp, 251)) {
            error_log("SMTP: RCPT TO rejected: $resp");
            fclose($socket);
            return false;
        }

        // ─── DATA
        $write('DATA');
        $resp = $read();
        if (!$expect($resp, 354)) {
            error_log("SMTP: DATA rejected: $resp");
            fclose($socket);
            return false;
        }

        // ─── ساخت هدرها و بدنه
        $headers  = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>\r\n";
        $headers .= "To: <$to>\r\n";
        $headers .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= $isHtml ? "Content-Type: text/html; charset=utf-8\r\n" : "Content-Type: text/plain; charset=utf-8\r\n";
        $headers .= "Content-Transfer-Encoding: base64\r\n";
        $headers .= "Date: " . date('r') . "\r\n";
        $headers .= "Message-ID: <" . bin2hex(random_bytes(16)) . "@" . ($_SERVER['SERVER_NAME'] ?? 'localhost') . ">\r\n";

        $body_b64 = chunk_split(base64_encode($body));
        $message = $headers . "\r\n" . $body_b64 . "\r\n.";

        // dot-stuffing (RFC 5321)
        $message = preg_replace('/^\./m', '..', $message);

        $write($message);
        $resp = $read();
        if (!$expect($resp, 250)) {
            error_log("SMTP: message rejected: $resp");
            fclose($socket);
            return false;
        }

        $write('QUIT');
        fclose($socket);
        return true;

    } catch (Throwable $e) {
        error_log("SMTP exception: " . $e->getMessage());
        return false;
    }
}