<?php

declare(strict_types=1);

namespace MarkSurvey\Storage;

/** Sortable 26-character identifiers that work the same in every database. */
final class Ulid
{
    private const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function make(): string
    {
        $time = (int) (microtime(true) * 1000);
        $id = '';
        for ($i = 0; $i < 10; $i++) {
            $id = self::ALPHABET[$time % 32] . $id;
            $time = intdiv($time, 32);
        }
        for ($i = 0; $i < 16; $i++) {
            $id .= self::ALPHABET[random_int(0, 31)];
        }
        return $id;
    }
}
