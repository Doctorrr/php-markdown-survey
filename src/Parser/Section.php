<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

final class Section
{
    public string $intro = '';

    /** @var list<Field> */
    public array $fields = [];

    public function __construct(public readonly string $title)
    {
    }
}
