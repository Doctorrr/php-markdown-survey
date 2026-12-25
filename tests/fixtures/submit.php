<?php

declare(strict_types=1);

// Helper process for the concurrency test.

use MarkSurvey\Config;
use MarkSurvey\I18n\Translator;
use MarkSurvey\Parser\SurveyParser;
use MarkSurvey\Storage\Database;
use MarkSurvey\Storage\ResponseStore;

require __DIR__ . '/../../src/autoload.php';

$input = json_decode($argv[1], true, 16, JSON_THROW_ON_ERROR);
$survey = new SurveyParser()->parse("---\ntitle: T\n---\n## S\n- [email] email | Email");
$store = new ResponseStore(Database::connect(new Config($input['config'], '')), 'secret');
$t = new Translator(__DIR__ . '/../../lang', 'en');
for ($i = 0; $i < 10; $i++) {
    $input['draft']
        ? $store->saveDraft('test', $survey, $t, $input['token'], ['email' => 'same@example.com'])
        : $store->submit('test', $survey, $t, $input['token'], ['email' => 'same@example.com'], true);
}
