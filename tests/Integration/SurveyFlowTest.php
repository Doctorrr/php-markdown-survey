<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Integration;

use MarkSurvey\Tests\AppTestCase;

final class SurveyFlowTest extends AppTestCase
{
    public function testFormIsAccessible(): void
    {
        $page = $this->get('/test/');
        self::assertSame(200, $page->status);
        $dom = \Dom\HTMLDocument::createFromString($page->body);
        self::assertSame('en', $dom->documentElement->getAttribute('lang'));
        self::assertSame(1, $dom->querySelectorAll('h1')->length);
        self::assertSame(1, $dom->querySelectorAll('main')->length);
        $ids = [];
        foreach ($dom->querySelectorAll('[id]') as $element) {
            $ids[] = $element->getAttribute('id');
        }
        self::assertSame($ids, array_unique($ids), 'ids must be unique');
        foreach ($dom->querySelectorAll('input:not([type=hidden]), select, textarea') as $control) {
            $id = $control->getAttribute('id');
            $named = $dom->querySelector("label[for=\"{$id}\"]") !== null || $control->hasAttribute('aria-label');
            self::assertTrue($named, "{$id} has no label");
        }
        foreach ($dom->querySelectorAll('fieldset') as $fieldset) {
            self::assertNotNull($fieldset->querySelector('legend'));
        }
        foreach ($dom->querySelectorAll('[aria-describedby]') as $element) {
            foreach (explode(' ', $element->getAttribute('aria-describedby')) as $id) {
                self::assertContains($id, $ids);
            }
        }
    }

    public function testSubmitStoresBothVersionsAndRedirects(): void
    {
        $response = $this->post([
            'company' => 'Acme', 'email' => 'A@b.co', 'kind' => 'b', 'tags' => ['y', 'x'], 'score' => '0',
            'links' => ['e.com', '', '@acme'], 'consent' => '1',
        ]);
        self::assertSame(303, $response->status);
        self::assertSame('/test/?lang=en&done=1', $response->headers['Location']);
        self::assertEquals([
            'company' => 'Acme', 'email' => 'A@b.co', 'kind' => 'b', 'tags' => ['y', 'x'],
            'links' => ['e.com', '@acme'], 'score' => 0, 'consent' => true,
        ], $this->data());
        $row = $this->rows()[0];
        self::assertEquals([
            ['q' => 'Company', 'a' => 'Acme'], ['q' => 'Email', 'a' => 'A@b.co'], ['q' => 'Kind', 'a' => 'Label B'],
            ['q' => 'Tags', 'a' => 'Tag Y, Tag X'], ['q' => 'Links', 'a' => "e.com\n@acme"],
            ['q' => 'Score', 'a' => '0'], ['q' => 'I agree', 'a' => 'Yes'],
        ], json_decode($row['data_text'], true));
        self::assertNotNull($row['completed_at']);
        self::assertNotNull($row['consent_at']);
        self::assertNull($row['consent_invite_at']);
        self::assertStringContainsString('Bye, <strong>friend</strong>', $this->get('/test/', ['done' => '1'])->body);
    }

    public function testInvalidSubmissionKeepsAnswersAndExplainsErrors(): void
    {
        $response = $this->post(['email' => 'nope', 'pain' => 'Long story', 'score' => '9']);
        self::assertSame(422, $response->status);
        self::assertSame([], $this->rows());
        self::assertStringContainsString('Long story</textarea>', $response->body);
        self::assertStringContainsString('href="#f-company"', $response->body);
        self::assertStringContainsString('must be an email address', $response->body);
        self::assertStringContainsString('Your consent is needed', $response->body);
        self::assertStringContainsString('value="nope"', $response->body);
    }

    public function testAutosaveCreatesThenUpdatesDraft(): void
    {
        $first = $this->post(['_action' => 'autosave', 'company' => 'Ac', 'email' => 'half@']);
        self::assertSame(['ok' => true, 'completed' => false], json_decode($first->body, true));
        self::assertSame(['company' => 'Ac'], $this->data());
        $this->post(['_action' => 'autosave', 'company' => 'Acme', 'email' => 'a@b.co']);
        self::assertCount(1, $this->rows());
        self::assertSame('a@b.co', $this->rows()[0]['email']);
        self::assertNull($this->rows()[0]['completed_at']);
    }

    public function testUnchangedAutosaveDoesNotDuplicate(): void
    {
        $this->post(['_action' => 'autosave', 'company' => 'Acme']);
        $this->post(['_action' => 'autosave', 'company' => 'Acme']);
        self::assertCount(1, $this->rows());
    }

    public function testEmptyDraftIsNotStored(): void
    {
        $this->post(['_action' => 'autosave', 'consent' => '1']);
        self::assertSame([], $this->rows());
    }

    public function testAutosaveCanWaitForConsent(): void
    {
        $this->configure(['autosave_requires_consent' => true]);
        $this->post(['_action' => 'autosave', 'company' => 'Acme']);
        self::assertSame([], $this->rows());
        $this->post(['_action' => 'autosave', 'company' => 'Acme', 'consent' => '1']);
        self::assertCount(1, $this->rows());
    }

    public function testDraftBecomesCompletedAndAutosaveNoLongerChangesIt(): void
    {
        $this->post(['_action' => 'autosave', 'company' => 'Draft']);
        $this->post(['company' => 'Final', 'consent' => '1']);
        $late = $this->post(['_action' => 'autosave', 'company' => 'Late']);
        self::assertTrue(json_decode($late->body, true)['completed']);
        self::assertCount(1, $this->rows());
        self::assertSame('Final', $this->data()['company']);
    }

    public function testRepeatedSubmissionUpdatesByToken(): void
    {
        $this->post(['company' => 'One', 'consent' => '1']);
        $this->post(['company' => 'Two', 'consent' => '1']);
        self::assertCount(1, $this->rows());
        self::assertSame('Two', $this->data()['company']);
    }

    public function testRepeatedSubmissionUpdatesByEmailAndRemovesTheDraft(): void
    {
        $other = str_repeat('b', 32);
        $this->post(['company' => 'One', 'email' => 'a@b.co', 'consent' => '1']);
        $id = $this->rows()[0]['id'];
        $this->post(['_action' => 'autosave', 'company' => 'Tw', '_token' => $other]);
        self::assertCount(2, $this->rows());
        $this->post(['company' => 'Two', 'email' => 'A@B.co', 'consent' => '1', '_token' => $other]);
        self::assertCount(1, $this->rows());
        self::assertSame($id, $this->rows()[0]['id']);
        self::assertSame('Two', $this->data()['company']);
    }

    public function testEmailMatchingCanBeTurnedOff(): void
    {
        $this->configure(['match_by_email' => false]);
        $this->post(['company' => 'One', 'email' => 'a@b.co', 'consent' => '1']);
        $this->post(['company' => 'Two', 'email' => 'a@b.co', 'consent' => '1', '_token' => str_repeat('b', 32)]);
        self::assertCount(2, $this->rows());
    }

    public function testSameTokenInTwoSurveysStaysSeparate(): void
    {
        file_put_contents($this->dir . '/surveys/other.en.md', self::SURVEY);
        $this->post(['company' => 'One', 'email' => 'a@b.co', 'consent' => '1']);
        $this->post(['company' => 'Two', 'email' => 'a@b.co', 'consent' => '1'], [], '/other/');
        self::assertCount(2, $this->rows());
    }

    public function testRoutingAndLanguageSwitcher(): void
    {
        self::assertStringNotContainsString('dropdown-menu', $this->get('/test/')->body);
        file_put_contents($this->dir . '/surveys/test.ru.md', str_replace('Test survey', 'Тест', self::SURVEY));
        $page = $this->get('/test/', ['lang' => 'ru'])->body;
        self::assertStringContainsString('<html lang="ru"', $page);
        self::assertStringContainsString('dropdown-menu', $page);
        self::assertStringContainsString('href="/test/?lang=en"', $page);
        self::assertStringContainsString('lang="en"', $this->get('/test/', ['lang' => 'xx'])->body);
        self::assertSame('/test/?lang=ru', $this->get('/test', ['lang' => 'ru'])->headers['Location']);
        self::assertSame('/demo/', $this->get('/')->headers['Location']);
        self::assertSame(404, $this->get('/nothing/')->status);
    }

    public function testAgentToolHasNoConsentOrHiddenFields(): void
    {
        preg_match('~id="ms-agent-schema">(.+?)</script>~s', $this->get('/test/')->body, $m);
        $tool = json_decode($m[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['company', 'email', 'pain', 'kind', 'tags', 'links', 'score'],
            array_keys($tool['inputSchema']['properties']),
        );
        self::assertStringNotContainsString('id="ms-agent-copy"', $this->get('/test/')->body);
        file_put_contents($this->dir . '/surveys/test.en.md', self::SURVEY . "\n# @agent-prompt\nHelp <me>");
        self::assertStringContainsString('Help &lt;me&gt;</textarea>', $this->get('/test/')->body);
    }

    public function testBrokenSurveyShowsAPlainErrorAndIsLogged(): void
    {
        file_put_contents($this->dir . '/surveys/bad.en.md', "---\ntitle: X\n---\n## S\n- [nope] a | A");
        $response = $this->get('/bad/');
        self::assertSame(503, $response->status);
        self::assertStringNotContainsString('nope', $response->body);
        self::assertStringContainsString('bad.en.md: Line 5', file_get_contents($this->dir . '/app.log'));
    }

    public function testParallelRequestsKeepOneRow(): void
    {
        $processes = [];
        for ($i = 0; $i < 12; $i++) {
            $processes[] = proc_open(
                [PHP_BINARY, __DIR__ . '/../fixtures/submit.php', json_encode([
                    'config' => ['data_dir' => $this->dir, 'db' => $this->config->get('db')],
                    'token' => $i % 2 === 0 ? self::TOKEN : str_repeat(dechex($i), 32),
                    'draft' => $i % 3 === 0,
                ])],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i],
            );
        }
        foreach ($processes as $i => $process) {
            $output = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]);
            self::assertSame(0, proc_close($process), $output);
        }
        $completed = array_filter($this->rows(), static fn (array $r): bool => $r['completed_at'] !== null);
        self::assertCount(1, $completed, 'one email must stay one completed response');
    }

    public function testButtonsCanBeHidden(): void
    {
        self::assertStringContainsString('id="ms-clear"', $this->get('/test/')->body);
        self::assertStringContainsString('Edit my answers', $this->get('/test/', ['done' => '1'])->body);
        $this->configure(['form' => ['clear_button' => false, 'edit_link' => false]]);
        self::assertStringNotContainsString('id="ms-clear"', $this->get('/test/')->body);
        self::assertStringNotContainsString('Edit my answers', $this->get('/test/', ['done' => '1'])->body);
    }

    public function testBrowserValidationIsOn(): void
    {
        $html = $this->get('/test/')->body;
        self::assertStringNotContainsString('novalidate', $html);
        self::assertMatchesRegularExpression('/<input[^>]* required[ >]/', $html);
    }
}
