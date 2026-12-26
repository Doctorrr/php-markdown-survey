<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LintTest extends TestCase
{
    /** @return array<string,array{string,int}> */
    public static function translations(): array
    {
        $radio = "- [radio] size | Размер\n";
        return [
            'same fields' => [$radio . "  - s: Малый\n  - l: Большой\n", 0],
            'different option value' => [$radio . "  - s: Малый\n  - xl: Большой\n", 1],
            'different key' => ["- [radio] razmer | Размер\n  - s: Малый\n  - l: Большой\n", 1],
            'missing PDF' => ["Text with a [policy](no-such-file.pdf).\n\n" . $radio . "  - s: Малый\n  - l: Большой\n", 1],
            'different type' => ["- [select] size | Размер\n  - s: Малый\n  - l: Большой\n", 1],
        ];
    }

    #[DataProvider('translations')]
    public function testMistakesAreReported(string $russian, int $expected): void
    {
        $dir = sys_get_temp_dir() . '/marksurvey-lint-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $head = "---\ntitle: T\n---\n\n## S\n\n";
        file_put_contents("{$dir}/a.en.md", $head . "- [radio] size | Size\n  - s: Small\n  - l: Large\n");
        file_put_contents("{$dir}/a.ru.md", $head . $russian);
        exec(sprintf(
            '%s %s %s %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__, 2) . '/bin/lint.php'),
            escapeshellarg("{$dir}/a.en.md"),
            escapeshellarg("{$dir}/a.ru.md"),
        ), $output, $status);
        array_map(unlink(...), glob($dir . '/*') ?: []);
        rmdir($dir);
        self::assertSame($expected, $status, implode("\n", $output));
    }
}
