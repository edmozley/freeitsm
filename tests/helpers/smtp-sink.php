<?php
/* 🔴 NEVER OVER THE WEB. See tests/web-exposure-guard.php. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * A tiny SMTP catcher for tests (7.0.0 PO stage 3): listens on 127.0.0.1:<port>, accepts
 * <count> messages without TLS or a login, and writes each one, raw, to <outfile> (appended).
 * Nothing is ever delivered anywhere - it is how a test proves an email (and its
 * attachment) left FreeITSM without emailing a real person.
 *
 *   php tests/helpers/smtp-sink.php <port> <outfile> [count=1] [seconds=30]
 *
 * Started by a test with proc_open() before the send, read after it.
 */
[$port, $out] = [(int)($argv[1] ?? 0), (string)($argv[2] ?? '')];
$count = max(1, (int)($argv[3] ?? 1));
$deadline = time() + max(5, (int)($argv[4] ?? 30));
if ($port <= 0 || $out === '') { fwrite(STDERR, "usage: smtp-sink.php <port> <outfile> [count] [seconds]\n"); exit(2); }

$server = @stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$server) { fwrite(STDERR, "cannot listen: $errstr\n"); exit(1); }
echo "listening\n";
fflush(STDOUT);

while ($count > 0 && time() < $deadline) {
    $c = @stream_socket_accept($server, max(1, $deadline - time()));
    if (!$c) continue;
    stream_set_timeout($c, 10);
    $say = function (string $line) use ($c) { fwrite($c, $line . "\r\n"); };
    $say('220 zz-sink ready');
    $data = null;
    while (($line = fgets($c)) !== false) {
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($data !== null) {
            if (rtrim($line, "\r\n") === '.') { file_put_contents($out, $data . "\n=====\n", FILE_APPEND); $data = null; $say('250 OK queued'); $count--; continue; }
            $data .= $line;
            continue;
        }
        if ($cmd === 'EHLO' || $cmd === 'HELO') { $say('250-zz-sink'); $say('250 8BITMIME'); }
        elseif ($cmd === 'DATA') { $data = ''; $say('354 go ahead'); }
        elseif ($cmd === 'QUIT') { $say('221 bye'); break; }
        elseif ($cmd === 'RSET' || $cmd === 'NOOP' || $cmd === 'MAIL' || $cmd === 'RCPT') { $say('250 OK'); }
        else { $say('250 OK'); }
    }
    fclose($c);
}
fclose($server);
