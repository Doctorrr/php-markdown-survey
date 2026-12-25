<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

interface Notifier
{
    /**
     * Sends one message or throws.
     *
     * @param list<array{q:string,a:string}> $answers empty when answers must not be included
     */
    public function send(string $subject, string $summary, array $answers): void;

    public function includesAnswers(): bool;
}
