<?php

declare(strict_types=1);

namespace MarkSurvey;

/** Append-only log. Never pass answers, passwords or bot tokens here. */
final class Log
{
    public function __construct(private readonly string $file)
    {
    }

    public function write(string $level, string $message): void
    {
        $message = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message) ?? '';
        $line = sprintf("%s [%s] %s\n", gmdate('Y-m-d\TH:i:s\Z'), $level, $message);
        if (@file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('MarkSurvey: ' . trim($line));
        }
    }
}
