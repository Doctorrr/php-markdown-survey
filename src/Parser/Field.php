<?php

declare(strict_types=1);

namespace MarkSurvey\Parser;

final class Field
{
    public const array TYPES = [
        'text', 'textarea', 'email', 'url', 'urls', 'tel', 'number', 'select',
        'radio', 'checkbox', 'checkboxes', 'scale', 'consent', 'consent_invite',
    ];
    public const array CHOICE_TYPES = ['select', 'radio', 'checkboxes'];
    public const array RANGE_TYPES = ['scale', 'number'];
    public const array CONSENT_TYPES = ['consent', 'consent_invite'];

    /** @var array<string,string> option value => label */
    public array $options = [];

    public function __construct(
        public readonly string $type,
        public readonly string $key,
        public readonly string $label,
        public readonly string $hint,
        public readonly bool $required,
        public readonly int $line,
        public readonly ?int $min = null,
        public readonly ?int $max = null,
    ) {
    }

    public function isMultiple(): bool
    {
        return $this->type === 'checkboxes' || $this->type === 'urls';
    }

    public function isConsent(): bool
    {
        return in_array($this->type, self::CONSENT_TYPES, true);
    }

    public function isBoolean(): bool
    {
        return $this->type === 'checkbox' || $this->isConsent();
    }

    /** Label without Markdown markup, for notifications, stored answers and agents. */
    public function plainLabel(): string
    {
        $text = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $this->label) ?? $this->label;
        return str_replace(['**', '`'], '', $text);
    }
}
