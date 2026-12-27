<?php

declare(strict_types=1);

/*
 * Checks surveys, their links and images, differences between their languages, and brand colors. Run it after every edit:
 *
 *   php bin/lint.php                     all surveys
 *   php bin/lint.php surveys/my.en.md    one file
 */

use MarkSurvey\Config;
use MarkSurvey\Parser\ParseException;
use MarkSurvey\Parser\SurveyParser;
use MarkSurvey\Render\Analytics;
use MarkSurvey\Render\Brand;
use MarkSurvey\Render\Markdown;

if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/src/autoload.php';

$failed = false;
$languages = [];
$broken = [];
$markdown = new Markdown($root, '', static function (string $message) use (&$broken): void {
    $broken[$message] = $message;
});
foreach (array_slice($argv, 1) ?: (glob($root . '/surveys/*.md') ?: []) as $file) {
    try {
        $survey = (new SurveyParser())->parse((string) file_get_contents($file));
        $fields = [];
        foreach ($survey->fields() as $key => $field) {
            $fields[$key] = [$field->type, $field->required, $field->min, $field->max, array_keys($field->options)];
        }
        $languages[explode('.', basename($file))[0]][basename($file)] = $fields;
        // Rendering reports links and images that would not work on the page.
        $broken = [];
        $markdown->block($survey->welcome);
        $markdown->block($survey->thanks);
        foreach ($survey->sections as $section) {
            $markdown->block($section->intro);
            foreach ($section->fields as $field) {
                $markdown->inline($field->label);
                $markdown->inline($field->hint);
                array_map($markdown->inline(...), $field->options);
            }
        }
        if ($broken === []) {
            printf("OK    %s: %d fields\n", basename($file), count($survey->fields()));
        }
        foreach ($broken as $message) {
            $failed = true;
            printf("ERROR %s: %s\n", basename($file), $message);
        }
        foreach ($survey->warnings as $warning) {
            echo "      warning: {$warning}\n";
        }
    } catch (ParseException $e) {
        $failed = true;
        printf("ERROR %s: %s\n", basename($file), $e->getMessage());
    }
}
// Different keys or options make answers impossible to compare and get lost when the visitor switches the language.
foreach ($languages as $files) {
    $base = array_key_first($files);
    foreach ($files as $file => $fields) {
        foreach (array_keys($files[$base] + $fields) as $key) {
            if (($files[$base][$key] ?? null) !== ($fields[$key] ?? null)) {
                $failed = true;
                echo "ERROR {$file}: field \"{$key}\" differs from {$base} (key, type, \"*\", range or option values)\n";
            }
        }
    }
}
$problems = Brand::load($root . '/brand.json')->contrastProblems();
foreach ($problems as $problem) {
    $failed = true;
    echo "ERROR brand.json: {$problem}\n";
}
if ($problems === []) {
    echo "OK    brand.json: contrast meets WCAG 2.2 AA\n";
}
foreach (new Analytics('', (array) Config::load($root)->get('analytics.hosts', []))->invalidHosts as $host) {
    $failed = true;
    echo "ERROR config: analytics.hosts: \"{$host}\" must look like https://example.com, without a path\n";
}
exit($failed ? 1 : 0);
