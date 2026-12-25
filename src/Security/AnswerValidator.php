<?php

declare(strict_types=1);

namespace MarkSurvey\Security;

use MarkSurvey\I18n\Translator;
use MarkSurvey\Parser\Field;
use MarkSurvey\Parser\Survey;

/** Turns raw POST data into typed answers. Only keys declared in the survey are ever read. */
final class AnswerValidator
{
    /** @var array<string,string> */
    public array $errors = [];

    public function __construct(
        private readonly Sanitizer $sanitizer,
        private readonly Translator $t,
        private readonly int $textLimit,
        private readonly int $textareaLimit,
        private readonly int $maxLinks,
    ) {
    }

    /**
     * @param array<array-key,mixed> $post
     * @param bool $draft true drops or shortens invalid values instead of reporting them
     * @return array<string,mixed> answers without empty values
     */
    public function answers(Survey $survey, array $post, bool $draft): array
    {
        $this->errors = [];
        $answers = [];
        foreach ($survey->fields() as $key => $field) {
            $value = $this->value($field, $post[$key] ?? null, $draft);
            $empty = $value === null || $value === '' || $value === [] || $value === false;
            if (!$empty) {
                $answers[$key] = $value;
            } elseif ($field->required && !isset($this->errors[$key])) {
                $this->fail($field, $field->isConsent() ? 'err_consent' : 'err_required');
            }
        }
        if ($draft) {
            $this->errors = [];
        }
        return $answers;
    }

    private function value(Field $field, mixed $raw, bool $draft): mixed
    {
        if ($field->isBoolean()) {
            return $raw === '1';
        }
        if ($field->isMultiple()) {
            return $this->multiple($field, is_array($raw) ? $raw : [], $draft);
        }
        if (!is_string($raw)) {
            return null;
        }
        if (in_array($field->type, ['select', 'radio'], true)) {
            if ($raw === '' || isset($field->options[$raw])) {
                return $raw;
            }
            $this->fail($field, 'err_choice');
            return null;
        }
        $value = $this->text($field, $raw, $draft);
        if ($value === '') {
            return '';
        }
        switch ($field->type) {
            case 'email':
                if (filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
                    $this->fail($field, 'err_email');
                    return $draft ? null : $value;
                }
                return $value;
            case 'tel':
                if (!preg_match('/^(?=(?:.*\d){5})[0-9+()\-. \/x#]+$/D', $value)) {
                    $this->fail($field, 'err_tel');
                    return $draft ? null : $value;
                }
                return $value;
            case 'number':
            case 'scale':
                return $this->number($field, $value, $draft);
            default:
                return $value;
        }
    }

    private function text(Field $field, string $raw, bool $draft): string
    {
        $limit = $field->type === 'textarea' ? $this->textareaLimit : $this->textLimit;
        $value = $this->sanitizer->clean($raw);
        if ($field->type !== 'textarea') {
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        }
        if (mb_strlen($value, 'UTF-8') > $limit) {
            $this->fail($field, 'err_long', ['n' => $limit]);
            // Keep a little more than the limit so the visitor can see and trim the text.
            $value = mb_substr($value, 0, $draft ? $limit : $limit * 2, 'UTF-8');
        }
        return $value;
    }

    private function number(Field $field, string $value, bool $draft): int|float|string|null
    {
        $normalized = str_replace([',', ' ', "\u{A0}"], ['.', '', ''], $value);
        $pattern = $field->type === 'scale' ? '/^-?\d{1,3}$/D' : '/^-?\d{1,15}(\.\d{1,6})?$/D';
        if (!preg_match($pattern, $normalized)) {
            $this->fail($field, $field->type === 'scale' ? 'err_choice' : 'err_number');
            return $draft ? null : $value;
        }
        $number = str_contains($normalized, '.') ? (float) $normalized : (int) $normalized;
        if ($field->min !== null && ($number < $field->min || $number > $field->max)) {
            $this->fail($field, 'err_range', ['min' => $field->min, 'max' => (int) $field->max]);
            return $draft ? null : $value;
        }
        return $number;
    }

    /**
     * @param array<array-key,mixed> $raw
     * @return list<string>
     */
    private function multiple(Field $field, array $raw, bool $draft): array
    {
        $limit = $field->type === 'urls' ? $this->maxLinks : count($field->options);
        $values = [];
        foreach (array_slice(array_values($raw), 0, $limit) as $item) {
            if (!is_string($item)) {
                continue;
            }
            if ($field->type === 'checkboxes') {
                if (!isset($field->options[$item])) {
                    $this->fail($field, 'err_choice');
                    continue;
                }
            } else {
                $item = $this->text($field, $item, $draft);
            }
            if ($item !== '' && !in_array($item, $values, true)) {
                $values[] = $item;
            }
        }
        return $values;
    }

    /** @param array<string,string|int> $replace */
    private function fail(Field $field, string $message, array $replace = []): void
    {
        $this->errors[$field->key] ??= $this->t->get($message, ['field' => $field->plainLabel()] + $replace);
    }
}
