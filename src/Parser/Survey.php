<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

final class Survey
{
    public string $title = '';
    public string $description = '';
    public ?int $minutes = null;
    public string $welcome = '';
    public string $thanks = '';
    public string $agentPrompt = '';

    /** @var list<Section> */
    public array $sections = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @return array<string,Field> */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->sections as $section) {
            foreach ($section->fields as $field) {
                $fields[$field->key] = $field;
            }
        }
        return $fields;
    }

    public function field(string $key): ?Field
    {
        return $this->fields()[$key] ?? null;
    }

    public function questionCount(): int
    {
        return count(array_filter($this->fields(), static fn (Field $f): bool => !$f->isConsent()));
    }
}
