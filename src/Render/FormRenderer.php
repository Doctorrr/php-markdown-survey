<?php

declare(strict_types=1);

namespace MarkSurvey\Render;

use MarkSurvey\I18n\Translator;
use MarkSurvey\Parser\Field;
use MarkSurvey\Parser\Survey;
use MarkSurvey\Parser\SurveyParser;

/** Renders a survey as an accessible Bootstrap form. */
final class FormRenderer
{
    private const array AUTOCOMPLETE = [
        'email' => 'email', 'tel' => 'tel', 'company' => 'organization', 'name' => 'name',
        'site' => 'url', 'website' => 'url', 'role' => 'organization-title', 'country' => 'country-name',
    ];

    /** The second class stops Yandex Metrica from recording what the visitor types. */
    private const string TEXT_CLASS = 'form-control ym-disable-keys';

    public function __construct(
        private readonly Markdown $markdown,
        private readonly Translator $t,
        private readonly int $textLimit,
        private readonly int $textareaLimit,
        private readonly int $maxLinks,
    ) {
    }

    /**
     * @param array<string,mixed>  $values
     * @param array<string,string> $errors field key => message; the empty key holds a form-level message
     */
    public function form(
        Survey $survey,
        string $name,
        string $action,
        string $csrf,
        string $token,
        array $values = [],
        array $errors = [],
        bool $autosave = true,
        bool $clearButton = true,
    ): string {
        $e = Html::e(...);
        $meta = [$this->t->get('questions', ['n' => $survey->questionCount()])];
        if ($survey->minutes !== null) {
            $meta[] = $this->t->get('minutes', ['n' => $survey->minutes]);
        }
        $html = '<div class="ms-intro"><h1>' . $e($survey->title) . '</h1>'
            . $this->markdown->block($survey->welcome)
            . '<p class="ms-meta">' . $e(implode(' · ', $meta)) . '</p></div>';
        $html .= $this->agentPanel($survey);
        $html .= $this->errorSummary($survey, $errors);
        $html .= '<form' . Html::attrs([
            'id' => 'survey-form', 'method' => 'post', 'action' => $action,
            'accept-charset' => 'UTF-8', 'tabindex' => '-1',
            'data-survey' => $name,
            'data-autosave' => $autosave ? '1' : '0',
            'data-server-values' => $values === [] ? '0' : '1',
            'data-max-links' => $this->maxLinks,
            'data-text' => json_encode($this->clientText(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]) . ">\n";
        $html .= '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
            . '<input type="hidden" name="_token" value="' . $e($token) . '">' . "\n";
        $html .= '<div class="ms-extra" aria-hidden="true"><label for="' . SurveyParser::HONEYPOT . '">'
            . $e($this->t->get('honeypot')) . '</label><input type="text" id="' . SurveyParser::HONEYPOT
            . '" name="' . SurveyParser::HONEYPOT . '" tabindex="-1" autocomplete="off"></div>' . "\n";
        $html .= '<p class="ms-note">' . $e($this->t->get('required_note')) . '</p>';

        foreach ($survey->sections as $i => $section) {
            $html .= "<section class=\"ms-card\" aria-labelledby=\"section-{$i}\"><h2 id=\"section-{$i}\">"
                . $e($section->title) . '</h2>';
            $html .= $this->markdown->block($section->intro);
            foreach ($section->fields as $field) {
                $html .= $this->field($field, $values[$field->key] ?? null, $errors[$field->key] ?? null);
            }
            $html .= "</section>\n";
        }
        $html .= '<div class="ms-actions"><button type="submit" class="btn btn-primary btn-lg">'
            . $e($this->t->get('submit')) . '</button>'
            . ($clearButton ? '<button type="button" class="btn ms-btn-quiet" id="ms-clear" hidden>'
                . $e($this->t->get('clear')) . '</button>' : '')
            . '</div>';
        $html .= '<p class="ms-status" id="ms-status" role="status" aria-live="polite"></p></form>';
        return $html . '<script type="application/json" id="ms-agent-schema">'
            . json_encode($this->agentTool($survey), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }

    /**
     * WebMCP tool definition. Consent fields and the honeypot are left out on purpose:
     * only the person may give consent, and only the person may submit.
     *
     * @return array<string,mixed>
     */
    public function agentTool(Survey $survey): array
    {
        $properties = [];
        $required = [];
        foreach ($survey->fields() as $field) {
            if ($field->isConsent()) {
                continue;
            }
            $description = trim($field->plainLabel() . '. ' . $field->hint);
            $options = array_map(
                static fn (string|int $value, string $label): array => ['const' => (string) $value, 'title' => $label],
                array_keys($field->options),
                $field->options,
            );
            $limit = $field->type === 'textarea' ? $this->textareaLimit : $this->textLimit;
            $properties[$field->key] = ['description' => $description] + match ($field->type) {
                'select', 'radio' => ['type' => 'string', 'oneOf' => $options],
                'checkboxes' => ['type' => 'array', 'uniqueItems' => true,
                    'items' => ['type' => 'string', 'oneOf' => $options]],
                'urls' => ['type' => 'array', 'maxItems' => $this->maxLinks,
                    'items' => ['type' => 'string', 'maxLength' => $this->textLimit]],
                'checkbox' => ['type' => 'boolean'],
                'scale' => ['type' => 'integer', 'minimum' => $field->min, 'maximum' => $field->max],
                'number' => ['type' => 'number'] + ($field->min === null ? []
                    : ['minimum' => $field->min, 'maximum' => $field->max]),
                default => ['type' => 'string', 'maxLength' => $limit],
            };
            if ($field->required) {
                $required[] = $field->key;
            }
        }
        // Required fields are described rather than enforced, so an agent can fill a part of the form.
        return [
            'name' => 'fill_survey',
            'title' => $survey->title,
            'description' => 'Fills in the survey "' . $survey->title . '" on this page without submitting it. '
                . 'Pass only facts the user has confirmed; leave out anything unknown. '
                . ($required === [] ? '' : 'Required for submission: ' . implode(', ', $required) . '. ')
                . 'The user must review the answers, give consent and press Submit personally.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => $properties === [] ? new \stdClass() : $properties,
                'additionalProperties' => false,
            ],
        ];
    }

    private function agentPanel(Survey $survey): string
    {
        if ($survey->agentPrompt === '') {
            return '';
        }
        $e = Html::e(...);
        return '<div class="ms-agent" id="ms-agent" hidden><button type="button" class="btn ms-btn-quiet" id="ms-agent-copy"'
            . ' aria-describedby="ms-agent-help">' . $e($this->t->get('agent_button')) . '</button>'
            . '<p id="ms-agent-help">' . $e($this->t->get('agent_help')) . '</p>'
            . '<p id="ms-agent-status" role="status" aria-live="polite"></p>'
            . '<textarea class="form-control" id="ms-agent-prompt" rows="5" readonly hidden aria-label="'
            . $e($this->t->get('agent_button')) . '">' . $e($survey->agentPrompt) . '</textarea></div>';
    }

    /** @param array<string,string> $errors */
    private function errorSummary(Survey $survey, array $errors): string
    {
        if ($errors === []) {
            return '';
        }
        $items = '';
        foreach ($errors as $key => $message) {
            $field = $survey->field((string) $key);
            $items .= '<li>' . ($field === null
                ? Html::e($message)
                : '<a href="#' . Html::e($this->focusId($field)) . '">' . Html::e($message) . '</a>') . '</li>';
        }
        return '<div class="ms-errors" id="ms-errors" role="alert" tabindex="-1"><h2>'
            . Html::e($this->t->get('errors_title')) . '</h2><ul>' . $items . '</ul></div>';
    }

    /** Id of the control that should receive focus for a field. */
    private function focusId(Field $field): string
    {
        return match ($field->type) {
            'radio', 'checkboxes', 'urls' => "f-{$field->key}-0",
            'scale' => "f-{$field->key}-{$field->min}",
            default => "f-{$field->key}",
        };
    }

    private function field(Field $field, mixed $value, ?string $error): string
    {
        $id = 'f-' . $field->key;
        $described = trim(($field->hint !== '' ? "{$id}-hint " : '') . ($error !== null ? "{$id}-error" : ''));
        $common = [
            'aria-describedby' => $described !== '' ? $described : null,
            'aria-invalid' => $error !== null ? 'true' : null,
        ];
        $star = $field->required
            ? ' <span class="ms-required"><span aria-hidden="true">*</span><span class="visually-hidden">('
                . Html::e($this->t->get('required')) . ')</span></span>'
            : '';
        $label = $this->markdown->inline($field->label) . $star;
        $hint = $field->hint === '' ? ''
            : "<div class=\"form-text\" id=\"{$id}-hint\">" . $this->markdown->inline($field->hint) . '</div>';
        $message = $error === null ? '' : "<div class=\"ms-error\" id=\"{$id}-error\">" . Html::e($error) . '</div>';

        if ($field->isBoolean()) {
            return '<div class="ms-field form-check"><input' . Html::attrs([
                'type' => 'checkbox', 'class' => 'form-check-input', 'id' => $id, 'name' => $field->key, 'value' => '1',
                'checked' => $value === true, 'required' => $field->required,
                'data-consent' => $field->isConsent(),
            ] + $this->hints($field) + $common) . "><label class=\"form-check-label\" for=\"{$id}\">{$label}</label>{$hint}{$message}</div>\n";
        }
        if (in_array($field->type, ['radio', 'checkboxes', 'scale', 'urls'], true)) {
            return '<fieldset' . Html::attrs(['class' => 'ms-field', 'id' => $id] + $common) . "><legend>{$label}</legend>"
                . $hint . $this->group($field, $value) . $message . "</fieldset>\n";
        }
        return "<div class=\"ms-field\"><label class=\"form-label\" for=\"{$id}\">{$label}</label>{$hint}"
            . $this->control($field, $value, $id, $common) . $message . "</div>\n";
    }

    private function group(Field $field, mixed $value): string
    {
        $id = 'f-' . $field->key;
        if ($field->type === 'urls') {
            $links = is_array($value) ? array_values($value) : [];
            $html = '<div class="ms-links">';
            for ($i = 0, $count = max(3, count($links)); $i < min($count, $this->maxLinks); $i++) {
                $html .= '<input' . Html::attrs([
                    'type' => 'text', 'inputmode' => 'url', 'class' => self::TEXT_CLASS, 'id' => "{$id}-{$i}",
                    'name' => $field->key . '[]', 'value' => $links[$i] ?? '', 'maxlength' => $this->textLimit,
                    'autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false',
                    'aria-label' => $this->t->get('link_n', ['n' => $i + 1]),
                ]) . '>';
            }
            return $html . '</div><button type="button" class="btn ms-btn-quiet btn-sm mt-2 ms-add-link" hidden>'
                . Html::e($this->t->get('add_link')) . '</button>';
        }
        if ($field->type === 'scale') {
            $options = [];
            for ($i = (int) $field->min; $i <= (int) $field->max; $i++) {
                $options[$i] = (string) $i;
            }
        } else {
            $options = $field->options;
        }
        $multiple = $field->type === 'checkboxes';
        $selected = array_map(strval(...), is_array($value) ? $value : ($value === null ? [] : [$value]));
        $html = $field->type === 'scale' ? '<div class="ms-scale">' : '';
        $index = 0;
        foreach ($options as $option => $label) {
            $optionId = $id . '-' . ($field->type === 'scale' ? $option : $index++);
            $html .= '<div class="form-check"><input' . Html::attrs([
                'type' => $multiple ? 'checkbox' : 'radio', 'class' => 'form-check-input', 'id' => $optionId,
                'name' => $field->key . ($multiple ? '[]' : ''), 'value' => $option,
                'checked' => in_array((string) $option, $selected, true),
                'required' => $field->required && !$multiple,
            ] + ($multiple ? [] : $this->hints($field))) . "><label class=\"form-check-label\" for=\"{$optionId}\">" . $this->markdown->inline($label)
                . '</label></div>';
        }
        return $html . ($field->type === 'scale' ? '</div>' : '');
    }

    /** @param array<string,string|null> $common */
    private function control(Field $field, mixed $value, string $id, array $common): string
    {
        $value = is_scalar($value) ? (string) $value : '';
        $base = ['id' => $id, 'name' => $field->key, 'required' => $field->required]
            + $this->hints($field) + $common;
        if ($field->type === 'textarea') {
            return '<textarea' . Html::attrs($base + [
                'class' => self::TEXT_CLASS, 'rows' => 4, 'maxlength' => $this->textareaLimit,
            ]) . ">\n" . Html::e($value) . '</textarea>';
        }
        if ($field->type === 'select') {
            $html = '<select' . Html::attrs($base + ['class' => 'form-select']) . '><option value="">'
                . Html::e($this->t->get('choose')) . '</option>';
            foreach ($field->options as $option => $label) {
                $html .= '<option' . Html::attrs(['value' => $option, 'selected' => (string) $option === $value]) . '>'
                    . Html::e($label) . '</option>';
            }
            return $html . '</select>';
        }
        [$type, $mode] = match ($field->type) {
            'email' => ['email', 'email'],
            'tel' => ['tel', 'tel'],
            'number' => ['text', 'decimal'],
            'url' => ['text', 'url'],
            default => ['text', null],
        };
        return '<input' . Html::attrs($base + [
            'type' => $type, 'inputmode' => $mode, 'class' => self::TEXT_CLASS, 'value' => $value,
            'maxlength' => $this->textLimit,
            'autocomplete' => self::AUTOCOMPLETE[$field->type] ?? self::AUTOCOMPLETE[$field->key] ?? null,
            'autocapitalize' => in_array($field->type, ['url', 'email'], true) ? 'none' : null,
            'spellcheck' => in_array($field->type, ['url', 'email'], true) ? 'false' : null,
        ]) . '>';
    }

    /**
     * Texts for the browser's own validation hints, the same as the server's errors.
     *
     * @return array<string,string|null>
     */
    private function hints(Field $field): array
    {
        $label = ['field' => $field->plainLabel()];
        return [
            'data-missing' => $field->required
                ? $this->t->get($field->isConsent() ? 'err_consent' : 'err_required', $label) : null,
            'data-mismatch' => $field->type === 'email' ? $this->t->get('err_email', $label) : null,
        ];
    }

    /** @return array<string,string> */
    private function clientText(): array
    {
        $keys = ['saved', 'save_failed', 'not_saved_completed', 'local_draft', 'clear_confirm', 'cleared',
            'link_n', 'agent_copied', 'agent_copy_failed', 'agent_filled'];
        $text = [];
        foreach ($keys as $key) {
            $text[$key] = $this->t->get($key);
        }
        return $text;
    }
}
