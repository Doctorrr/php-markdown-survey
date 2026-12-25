<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

/** Parses the MarkSurvey Markdown dialect. The format is specified in docs/FORMAT.md. */
final class SurveyParser
{
    /** Bait field name used by the honeypot; surveys cannot use it as a key. */
    public const string HONEYPOT = 'contact_url_confirm';

    private const string FIELD = '/^- \[([a-z_]+)(?::(-?\d+)-(\d+))?(\*)?\]\s*(.*)$/u';
    private const string KEY = '/^[a-z][a-z0-9_]{0,39}$/';
    private const string OPTION = '/^(?: {2,}|\t+)- (.+)$/u';

    public function parse(string $source): Survey
    {
        if (!mb_check_encoding($source, 'UTF-8')) {
            throw new ParseException('the file is not valid UTF-8', 1);
        }
        $source = str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $source) ?? '');
        // Control characters are never needed and would clash with renderer placeholders.
        $source = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $source) ?? '';
        $lines = explode("\n", $source);
        $survey = new Survey();
        $start = $this->frontMatter($lines, $survey);

        $block = null;
        $section = null;
        $field = null;
        $keys = [];
        $total = count($lines);
        for ($i = $start; $i < $total; $i++) {
            $line = rtrim($lines[$i]);
            $number = $i + 1;

            if (preg_match('/^# @([a-z-]+)$/', $line, $m)) {
                $block = match ($m[1]) {
                    'welcome' => 'welcome',
                    'thanks' => 'thanks',
                    'agent-prompt' => 'agentPrompt',
                    default => throw new ParseException("unknown block \"@{$m[1]}\"", $number),
                };
                $section = $field = null;
                continue;
            }
            if (preg_match('/^##\s+(.+)$/u', $line, $m)) {
                $section = new Section(trim($m[1]));
                $survey->sections[] = $section;
                $block = $field = null;
                continue;
            }
            if ($block !== null) {
                $survey->{$block} .= $line . "\n";
                continue;
            }
            if ($line === '') {
                continue;
            }
            if ($section === null) {
                throw new ParseException('text found before the first "## Section" or "# @block"', $number);
            }
            if (preg_match('/^- \[/', $line)) {
                $field = $this->field($line, $number, $keys, $survey);
                $keys[$field->key] = true;
                $section->fields[] = $field;
                continue;
            }
            if (preg_match(self::OPTION, $line, $m)) {
                $this->option($m[1], $field, $number, $survey);
                continue;
            }
            if ($field !== null) {
                throw new ParseException('unexpected text after a field; section text must come before fields', $number);
            }
            $section->intro .= $line . "\n";
        }
        $this->finish($survey, $total);
        return $survey;
    }

    /** @param list<string> $lines */
    private function frontMatter(array $lines, Survey $survey): int
    {
        if (rtrim($lines[0] ?? '') !== '---') {
            throw new ParseException('the file must start with front matter ("---")', 1);
        }
        for ($i = 1, $total = count($lines); $i < $total; $i++) {
            $line = trim($lines[$i]);
            if ($line === '---') {
                return $i + 1;
            }
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('/^([a-z_]+):\s*(.*)$/u', $line, $m)) {
                throw new ParseException('front matter lines must look like "key: value"', $i + 1);
            }
            $value = preg_replace('/^(["\'])(.*)\1$/u', '$2', $m[2]) ?? $m[2];
            switch ($m[1]) {
                case 'title':
                    $survey->title = $value;
                    break;
                case 'description':
                    $survey->description = $value;
                    break;
                case 'minutes':
                    if (!ctype_digit($value) || (int) $value < 1) {
                        throw new ParseException('"minutes" must be a positive whole number', $i + 1);
                    }
                    $survey->minutes = (int) $value;
                    break;
                default:
                    $survey->warnings[] = sprintf('Line %d: unknown front matter key "%s" is ignored', $i + 1, $m[1]);
            }
        }
        throw new ParseException('front matter is not closed with "---"', count($lines));
    }

    /** @param array<string,bool> $keys */
    private function field(string $line, int $number, array $keys, Survey $survey): Field
    {
        if (!preg_match(self::FIELD, $line, $m)) {
            throw new ParseException('invalid field; expected "- [type*] key | Label | Hint"', $number);
        }
        [, $type, $min, $max, $star, $rest] = $m;
        if (!in_array($type, Field::TYPES, true)) {
            throw new ParseException("unknown field type \"{$type}\"", $number);
        }
        $hasRange = $min !== '';
        if ($hasRange && !in_array($type, Field::RANGE_TYPES, true)) {
            throw new ParseException("type \"{$type}\" does not support a range", $number);
        }
        if ($type === 'scale' && !$hasRange) {
            [$min, $max, $hasRange] = ['1', '5', true];
        }
        if ($hasRange && (int) $min >= (int) $max) {
            throw new ParseException('the range must go from a smaller to a larger number', $number);
        }
        if ($type === 'scale' && (int) $max - (int) $min > 10) {
            throw new ParseException('a scale can have at most 11 points', $number);
        }

        $parts = array_map(
            static fn (string $p): string => trim(str_replace('\|', '|', $p)),
            preg_split('/(?<!\\\\)\|/u', $rest) ?: [],
        );
        $key = '';
        if (count($parts) > 1 && ($parts[0] === '' || preg_match(self::KEY, $parts[0]))) {
            $key = array_shift($parts);
        }
        $label = $parts[0] ?? '';
        if ($label === '') {
            throw new ParseException('the field has no label', $number);
        }
        if (count($parts) > 2) {
            throw new ParseException('too many "|" separators; write "\|" for a literal bar', $number);
        }
        if ($key === '') {
            $key = Slug::unique(Slug::make($label, 'field'), $keys + [self::HONEYPOT => true]);
            $survey->warnings[] = "Line {$number}: key \"{$key}\" was generated from the label; "
                . 'write it explicitly before publishing';
        }
        if ($key === self::HONEYPOT) {
            throw new ParseException("key \"{$key}\" is reserved", $number);
        }
        if (isset($keys[$key])) {
            throw new ParseException("duplicate key \"{$key}\"", $number);
        }
        return new Field(
            $type,
            $key,
            $label,
            $parts[1] ?? '',
            $type === 'consent' || ($star === '*' && $type !== 'consent_invite'),
            $number,
            $hasRange ? (int) $min : null,
            $hasRange ? (int) $max : null,
        );
    }

    private function option(string $text, ?Field $field, int $number, Survey $survey): void
    {
        if ($field === null || !in_array($field->type, Field::CHOICE_TYPES, true)) {
            throw new ParseException('options are allowed only under select, radio and checkboxes', $number);
        }
        if (preg_match('/^([a-z0-9][a-z0-9_-]{0,39}):\s+(.+)$/u', $text, $m)) {
            [, $value, $label] = $m;
            if (isset($field->options[$value])) {
                throw new ParseException("duplicate option \"{$value}\"", $number);
            }
        } else {
            $label = trim($text);
            $value = Slug::unique(Slug::make($label, 'option'), $field->options);
            $survey->warnings[] = "Line {$number}: option value \"{$value}\" was generated from its label";
        }
        $field->options[$value] = $label;
    }

    private function finish(Survey $survey, int $lastLine): void
    {
        foreach (['welcome', 'thanks', 'agentPrompt', 'title'] as $property) {
            $survey->{$property} = trim($survey->{$property});
        }
        if ($survey->title === '') {
            throw new ParseException('front matter has no "title"', 1);
        }
        $consents = [];
        foreach ($survey->fields() as $field) {
            if (in_array($field->type, Field::CHOICE_TYPES, true) && count($field->options) < 2) {
                throw new ParseException("\"{$field->key}\" needs at least two options", $field->line);
            }
            if ($field->isConsent()) {
                if (isset($consents[$field->type])) {
                    throw new ParseException("only one \"{$field->type}\" field is allowed", $field->line);
                }
                $consents[$field->type] = true;
            }
        }
        if ($survey->fields() === []) {
            throw new ParseException('the survey has no fields', $lastLine);
        }
        if ($survey->thanks === '') {
            $survey->warnings[] = 'No "# @thanks" block: a default message will be shown';
        }
    }
}
