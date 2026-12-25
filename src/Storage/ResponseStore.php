<?php

declare(strict_types=1);

namespace MarkSurvey\Storage;

use MarkSurvey\I18n\Translator;
use MarkSurvey\Parser\Field;
use MarkSurvey\Parser\Survey;

final class ResponseStore
{
    public function __construct(private readonly Database $db, private readonly string $secret)
    {
    }

    /**
     * Saves a draft. A completed response is never touched: it changes only through submit().
     *
     * @param array<string,mixed> $answers
     * @return bool false when the response is already completed
     */
    public function saveDraft(string $survey, Survey $form, Translator $t, string $token, array $answers): bool
    {
        $row = $this->row($form, $t, $answers);
        $hash = $this->tokenHash($token);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $updated = $this->db->run(
                'UPDATE responses SET locale = ?, email = ?, data = ?, data_text = ?, updated_at = ?'
                . ' WHERE survey = ? AND token_hash = ? AND completed_at IS NULL',
                [$t->locale, $row['email'], $row['data'], $row['data_text'], $row['now'], $survey, $hash],
            )->rowCount();
            if ($updated > 0) {
                return true;
            }
            $existing = $this->find($survey, 'token_hash', $hash);
            if ($existing !== null) {
                return $existing['completed_at'] === null;
            }
            try {
                $this->insert($survey, $t->locale, $hash, null, $row, null, null, null);
                return true;
            } catch (\PDOException $e) {
                if (!Database::isConflict($e)) {
                    throw $e;
                }
            }
        }
        return true;
    }

    /**
     * Completes a response. A repeated submission updates the earlier one, matched by token or by email.
     *
     * @param array<string,mixed> $answers
     * @return string response id
     */
    public function submit(
        string $survey,
        Survey $form,
        Translator $t,
        string $token,
        array $answers,
        bool $matchByEmail,
    ): string {
        $row = $this->row($form, $t, $answers);
        $hash = $this->tokenHash($token);
        $emailKey = $matchByEmail && $row['email'] !== null
            ? hash('sha256', mb_strtolower($row['email'], 'UTF-8'))
            : null;
        $consent = $this->hasConsent($form, $answers, 'consent') ? $row['now'] : null;
        $invite = $this->hasConsent($form, $answers, 'consent_invite') ? $row['now'] : null;

        return $this->db->transaction(
            function () use ($survey, $t, $hash, $emailKey, $row, $consent, $invite): string {
                $own = $this->find($survey, 'token_hash', $hash);
                $same = $emailKey === null ? null : $this->find($survey, 'email_key', $emailKey);
                $target = $same ?? $own;
                if ($target === null) {
                    return $this->insert($survey, $t->locale, $hash, $emailKey, $row, $consent, $invite, $row['now']);
                }
                if ($own !== null && $own['id'] !== $target['id']) {
                    $this->db->run('DELETE FROM responses WHERE id = ?', [$own['id']]);
                }
                $this->db->run(
                    'UPDATE responses SET locale = ?, token_hash = ?, email_key = ?, email = ?, data = ?, data_text = ?,'
                    . ' consent_at = ?, consent_invite_at = ?, updated_at = ?, completed_at = ? WHERE id = ?',
                    [
                        $t->locale, $hash, $emailKey, $row['email'], $row['data'], $row['data_text'],
                        $consent, $invite, $row['now'], $target['completed_at'] ?? $row['now'], $target['id'],
                    ],
                );
                return $target['id'];
            },
        );
    }

    /** @return array<string,mixed>|null */
    public function get(string $id): ?array
    {
        $row = $this->db->run('SELECT * FROM responses WHERE id = ?', [$id])->fetch();
        return $row === false ? null : $row;
    }

    /** @return array{id:string,completed_at:?string}|null */
    private function find(string $survey, string $column, string $value): ?array
    {
        $sql = match ($column) {
            'token_hash' => 'SELECT id, completed_at FROM responses WHERE survey = ? AND token_hash = ?',
            'email_key' => 'SELECT id, completed_at FROM responses WHERE survey = ? AND email_key = ?',
        };
        $row = $this->db->run($sql, [$survey, $value])->fetch();
        return $row === false ? null : $row;
    }

    /** @param array{email:?string,data:string,data_text:string,now:string} $row */
    private function insert(
        string $survey,
        string $locale,
        string $hash,
        ?string $emailKey,
        array $row,
        ?string $consent,
        ?string $invite,
        ?string $completed,
    ): string {
        $id = Ulid::make();
        $this->db->run(
            'INSERT INTO responses (id, survey, locale, token_hash, email_key, email, data, data_text,'
            . ' consent_at, consent_invite_at, created_at, updated_at, completed_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $survey, $locale, $hash, $emailKey, $row['email'], $row['data'], $row['data_text'],
                $consent, $invite, $row['now'], $row['now'], $completed,
            ],
        );
        return $id;
    }

    /**
     * @param array<string,mixed> $answers
     * @return array{email:?string,data:string,data_text:string,now:string}
     */
    private function row(Survey $form, Translator $t, array $answers): array
    {
        $email = null;
        $readable = [];
        foreach ($form->fields() as $key => $field) {
            if (!array_key_exists($key, $answers)) {
                continue;
            }
            if ($field->type === 'email') {
                $email ??= (string) $answers[$key];
            }
            $readable[] = ['q' => $field->plainLabel(), 'a' => $this->readable($field, $answers[$key], $t)];
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        return [
            'email' => $email,
            'data' => json_encode((object) $answers, $flags),
            'data_text' => json_encode($readable, $flags),
            'now' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    private function readable(Field $field, mixed $value, Translator $t): string
    {
        if ($field->isBoolean()) {
            return $t->get('yes');
        }
        $labels = array_map(
            static fn (mixed $v): string => $field->options[(string) $v] ?? (string) $v,
            is_array($value) ? $value : [$value],
        );
        return implode($field->type === 'urls' ? "\n" : ', ', $labels);
    }

    /** @param array<string,mixed> $answers */
    private function hasConsent(Survey $form, array $answers, string $type): bool
    {
        foreach ($form->fields() as $key => $field) {
            if ($field->type === $type) {
                return ($answers[$key] ?? false) === true;
            }
        }
        return false;
    }

    /** Only a keyed hash is stored, so a leaked database does not let anyone edit responses. */
    private function tokenHash(string $token): string
    {
        return hash_hmac('sha256', 'response|' . $token, $this->secret);
    }
}
