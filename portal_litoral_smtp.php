<?php
/**
 * Cliente SMTP (SSL/STARTTLS) con escritura completa y transcript opcional.
 */
class PortalLitoralSmtp
{
    private $cfg;
    private $lastTranscript = [];

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    public function getTranscript()
    {
        return $this->lastTranscript;
    }

    public function send($toEmail, $toName, $subject, $bodyText, array $attachments = [], array $extraRcpt = [])
    {
        $this->lastTranscript = [];
        $host = $this->cfg['smtp_host'];
        $port = (int)$this->cfg['smtp_port'];
        $user = $this->cfg['smtp_user'];
        $pass = $this->cfg['smtp_pass'];
        $fromEmail = $this->cfg['from_email'];
        $fromName = $this->cfg['from_name'];
        $timeout = (int)($this->cfg['smtp_timeout'] ?? 45);

        $remote = ($port === 465 ? 'ssl://' : '') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
        if (!$fp) {
            throw new RuntimeException("No conecta SMTP ({$errno}): {$errstr}");
        }
        stream_set_timeout($fp, $timeout);

        $this->expect($fp, 220, 'BANNER');
        $this->cmd($fp, 'EHLO portal-litoral', 250, 'EHLO');

        if ($port !== 465) {
            $this->cmd($fp, 'STARTTLS', 220, 'STARTTLS');
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('No se pudo iniciar TLS');
            }
            $this->cmd($fp, 'EHLO portal-litoral', 250, 'EHLO2');
        }

        $this->cmd($fp, 'AUTH LOGIN', 334, 'AUTH');
        $this->cmd($fp, base64_encode($user), 334, 'USER');
        $this->cmd($fp, base64_encode($pass), 235, 'PASS');

        $this->cmd($fp, 'MAIL FROM:<' . $fromEmail . '>', 250, 'MAIL');
        $this->cmd($fp, 'RCPT TO:<' . $toEmail . '>', [250, 251], 'RCPT');
        foreach ($extraRcpt as $rcpt) {
            $rcpt = trim((string)$rcpt);
            if ($rcpt === '' || strcasecmp($rcpt, $toEmail) === 0) {
                continue;
            }
            $this->cmd($fp, 'RCPT TO:<' . $rcpt . '>', [250, 251], 'RCPT2');
        }
        $this->cmd($fp, 'DATA', 354, 'DATA');

        $boundary = 'bnd_' . bin2hex(random_bytes(8));
        $msgid = '<' . bin2hex(random_bytes(12)) . '@barrioscomputacion.com.ar>';

        $headers = [];
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'From: ' . $this->encodeAddress($fromName, $fromEmail);
        $headers[] = 'To: ' . $this->encodeAddress($toName, $toEmail);
        $headers[] = 'Reply-To: <' . $fromEmail . '>';
        $headers[] = 'Return-Path: <' . $fromEmail . '>';
        $headers[] = 'Message-ID: ' . $msgid;
        $headers[] = 'Subject: ' . $this->encodeHeader($subject);
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
        $headers[] = 'X-Mailer: PortalLitoral/1.1';

        $data = implode("\r\n", $headers) . "\r\n\r\n";
        $data .= '--' . $boundary . "\r\n";
        $data .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $data .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $data .= chunk_split(base64_encode($bodyText), 76, "\r\n") . "\r\n";

        foreach ($attachments as $att) {
            $path = $att['path'];
            $name = $att['name'];
            if (!is_file($path)) {
                continue;
            }
            $bin = file_get_contents($path);
            if ($bin === false) {
                continue;
            }
            $safe = $this->safeFilename($name);
            $data .= '--' . $boundary . "\r\n";
            $data .= 'Content-Type: application/pdf; name="' . $safe . "\"\r\n";
            $data .= "Content-Transfer-Encoding: base64\r\n";
            $data .= 'Content-Disposition: attachment; filename="' . $safe . "\"\r\n\r\n";
            $data .= chunk_split(base64_encode($bin), 76, "\r\n") . "\r\n";
        }

        $data .= '--' . $boundary . "--\r\n";

        // Dot-stuffing
        $lines = explode("\r\n", $data);
        foreach ($lines as $i => $line) {
            if (isset($line[0]) && $line[0] === '.') {
                $lines[$i] = '.' . $line;
            }
        }
        $payload = implode("\r\n", $lines);
        if (substr($payload, -2) !== "\r\n") {
            $payload .= "\r\n";
        }
        $payload .= ".\r\n";

        $written = $this->writeAll($fp, $payload);
        $this->lastTranscript[] = 'WROTE ' . $written . ' bytes msgid=' . $msgid;
        $this->expect($fp, 250, 'FINAL');
        $this->cmd($fp, 'QUIT', 221, 'QUIT');
        fclose($fp);

        return $msgid;
    }

    private function writeAll($fp, $data)
    {
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $n = fwrite($fp, substr($data, $off));
            if ($n === false || $n === 0) {
                $meta = stream_get_meta_data($fp);
                throw new RuntimeException('fwrite SMTP falló en offset ' . $off . (empty($meta['timed_out']) ? '' : ' (timeout)'));
            }
            $off += $n;
        }
        return $off;
    }

    private function encodeAddress($name, $email)
    {
        $name = trim((string)$name);
        if ($name === '') {
            return '<' . $email . '>';
        }
        return $this->encodeHeader($name) . ' <' . $email . '>';
    }

    private function encodeHeader($text)
    {
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }

    private function safeFilename($name)
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    }

    private function cmd($fp, $cmd, $expectCode, $label = 'CMD')
    {
        $this->writeAll($fp, $cmd . "\r\n");
        $this->expect($fp, $expectCode, $label);
    }

    private function expect($fp, $code, $label = 'RESP')
    {
        $resp = '';
        while (($line = fgets($fp, 515)) !== false) {
            $resp .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        if ($resp === '') {
            $meta = stream_get_meta_data($fp);
            throw new RuntimeException('SMTP sin respuesta en ' . $label . (empty($meta['timed_out']) ? '' : ' (timeout)'));
        }
        $got = (int)substr($resp, 0, 3);
        $okCodes = is_array($code) ? $code : [(int)$code];
        $this->lastTranscript[] = $label . ' ' . trim($resp);
        if (!in_array($got, $okCodes, true)) {
            throw new RuntimeException('SMTP error en ' . $label . ': ' . trim($resp));
        }
    }
}
