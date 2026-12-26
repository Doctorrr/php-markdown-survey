<?php

declare(strict_types=1);

// One-connection fake SMTP or Telegram server. Prints its port and writes everything it receives to a file.

[, $mode, $file] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:0');
echo substr((string) strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$client = stream_socket_accept($server, 20);
$received = '';
file_put_contents($file . '.peer', stream_socket_get_name($client, true));

if ($mode === 'telegram') {
    $length = 0;
    while (($line = fgets($client)) !== false) {
        $received .= $line;
        if (stripos($line, 'content-length:') === 0) {
            $length = (int) trim(substr($line, 15));
        }
        if ($line === "\r\n") {
            break;
        }
    }
    $received .= stream_get_contents($client, $length);
    file_put_contents($file, $received);
    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 11\r\nConnection: close\r\n\r\n{\"ok\":true}");
    fclose($client);
    exit;
}

fwrite($client, "220 ready\r\n");
$auth = 0;
$inData = false;
while (($line = fgets($client)) !== false) {
    $received .= $line;
    if ($inData) {
        if ($line === ".\r\n") {
            $inData = false;
            file_put_contents($file, $received);
            fwrite($client, "250 queued\r\n");
        }
        continue;
    }
    if ($auth > 0) {
        fwrite($client, --$auth > 0 ? "334 cGFzcw==\r\n" : ($mode === 'smtp-reject' ? "535 denied\r\n" : "235 ok\r\n"));
        continue;
    }
    if (str_starts_with($line, 'EHLO')) {
        fwrite($client, "250-fake\r\n250 AUTH LOGIN\r\n");
    } elseif (str_starts_with($line, 'AUTH')) {
        $auth = 2;
        fwrite($client, "334 dXNlcg==\r\n");
    } elseif (str_starts_with($line, 'DATA')) {
        $inData = true;
        fwrite($client, "354 go\r\n");
    } elseif (str_starts_with($line, 'QUIT')) {
        break;
    } else {
        fwrite($client, "250 ok\r\n");
    }
}
