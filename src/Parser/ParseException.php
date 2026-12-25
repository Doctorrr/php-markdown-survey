<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

final class ParseException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $surveyLine)
    {
        parent::__construct("Line {$surveyLine}: {$message}");
    }
}
