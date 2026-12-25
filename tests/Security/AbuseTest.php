<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Security;

use MarkSurvey\Security\ClientIp;
use MarkSurvey\Security\Csrf;
use MarkSurvey\Security\RateLimiter;
use MarkSurvey\Tests\AppTestCase;

final class AbuseTest extends AppTestCase
{
    public function testSubmitFloodIsStopped(): void
    {
        $this->configure(['rate_limit' => ['submit' => ['max' => 3]]]);
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(303, $this->post(['company' => "C{$i}", 'consent' => '1'])->status);
        }
        $blocked = $this->post(['company' => 'Blocked', 'consent' => '1']);
        self::assertSame(429, $blocked->status);
        self::assertGreaterThan(0, (int) $blocked->headers['Retry-After']);
        self::assertStringContainsString('value="Blocked"', $blocked->body, 'the visitor must not lose the answers');
        self::assertSame('C2', $this->data()['company']);
        self::assertSame(303, $this->post(['company' => 'Other', 'consent' => '1'], ['REMOTE_ADDR' => '198.51.100.7'])->status);
    }

    public function testAutosaveFloodIsStoppedSeparately(): void
    {
        $this->configure(['rate_limit' => ['autosave' => ['max' => 2]]]);
        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            $statuses[] = $this->post(['_action' => 'autosave', 'company' => "C{$i}"])->status;
        }
        self::assertSame([200, 200, 429, 429], $statuses);
        self::assertSame('C1', $this->data()['company']);
        self::assertSame(303, $this->post(['company' => 'Final', 'consent' => '1'])->status);
    }

    public function testGuessingTokensUsesUpTheLimit(): void
    {
        $this->configure(['rate_limit' => ['submit' => ['max' => 5]]]);
        $statuses = [];
        for ($i = 0; $i < 7; $i++) {
            $statuses[] = $this->rawPost(['_csrf' => time() . '.' . str_repeat('0', 64), '_token' => self::TOKEN])->status;
        }
        self::assertSame([403, 403, 403, 403, 403, 429, 429], $statuses);
    }

    public function testLimiterWindowExpiresAndCountsEveryHit(): void
    {
        $limiter = new RateLimiter($this->db(), 'secret');
        self::assertSame(0, $limiter->hit('s', '192.0.2.1', 2, 60, 1000));
        self::assertSame(0, $limiter->hit('s', '192.0.2.1', 2, 60, 1001));
        self::assertSame(50, $limiter->hit('s', '192.0.2.1', 2, 60, 1010));
        self::assertSame(0, $limiter->hit('s', '192.0.2.1', 2, 60, 1060));
        self::assertSame(0, $limiter->hit('other', '192.0.2.1', 2, 60, 1010));
        foreach ($this->db()->run('SELECT bucket FROM rate_limits')->fetchAll() as $row) {
            self::assertStringNotContainsString('192.0.2', $row['bucket'], 'addresses must not be stored');
        }
    }

    public function testForwardedForCannotBypassTheLimit(): void
    {
        $this->configure(['rate_limit' => ['submit' => ['max' => 1]]]);
        $this->post(['company' => 'A', 'consent' => '1'], ['HTTP_X_FORWARDED_FOR' => '1.1.1.1']);
        $second = $this->post(['company' => 'B', 'consent' => '1'], ['HTTP_X_FORWARDED_FOR' => '2.2.2.2']);
        self::assertSame(429, $second->status);
    }

    public function testClientAddressBehindTrustedProxy(): void
    {
        $proxies = ['10.0.0.1', '10.0.0.2'];
        self::assertSame('9.9.9.9', ClientIp::resolve('9.9.9.9', '1.1.1.1', $proxies));
        self::assertSame('8.8.8.8', ClientIp::resolve('10.0.0.1', '6.6.6.6, 8.8.8.8, 10.0.0.2', $proxies));
        self::assertSame('10.0.0.1', ClientIp::resolve('10.0.0.1', "x'; DROP", $proxies));
        self::assertSame(ClientIp::bucket('2001:db8:1:2::1'), ClientIp::bucket('2001:db8:1:2:ffff::9'));
        self::assertNotSame(ClientIp::bucket('2001:db8:1:2::1'), ClientIp::bucket('2001:db8:1:3::1'));
    }

    public function testHoneypotLooksSuccessfulButStoresNothing(): void
    {
        $bot = ['company' => 'Spam', 'consent' => '1', 'contact_url_confirm' => 'http://spam.example'];
        self::assertSame(303, $this->post($bot)->status);
        self::assertSame(200, $this->post(['_action' => 'autosave'] + $bot)->status);
        self::assertSame([], $this->rows());
    }

    public function testCsrfIsRequiredAndBound(): void
    {
        file_put_contents($this->dir . '/surveys/other.en.md', self::SURVEY);
        $form = $this->get('/other/');
        preg_match('/name="_csrf" value="([^"]+)"/', $form->body, $m);
        $fields = ['company' => 'A', 'consent' => '1', '_token' => self::TOKEN];
        $cookie = ['ms_sid' => $form->sessionCookie];
        self::assertSame(403, $this->rawPost($fields, $cookie)->status);
        self::assertSame(403, $this->rawPost($fields + ['_csrf' => $m[1]], $cookie)->status, 'token of another survey');
        self::assertSame(403, $this->rawPost($fields + ['_csrf' => $m[1]], [], [], '/other/')->status, 'no cookie');
        $stolen = ['ms_sid' => str_repeat('c', 32)];
        self::assertSame(403, $this->rawPost($fields + ['_csrf' => $m[1]], $stolen, [], '/other/')->status);
        self::assertSame(403, $this->rawPost(['_csrf' => ['x'], '_token' => ['x']], ['ms_sid' => ['x']])->status);
        self::assertSame([], $this->rows());
        self::assertSame(303, $this->rawPost($fields + ['_csrf' => $m[1]], $cookie, [], '/other/')->status);
    }

    public function testCsrfExpires(): void
    {
        $csrf = new Csrf('secret', 60);
        $session = str_repeat('a', 32);
        $token = $csrf->issue($session, 's', 1000);
        self::assertTrue($csrf->check($token, $session, 's', 1060));
        self::assertFalse($csrf->check($token, $session, 's', 1061));
        self::assertFalse($csrf->check($token, $session, 's', 999));
        self::assertFalse(new Csrf('other', 60)->check($token, $session, 's', 1000));
        self::assertFalse($csrf->check('1050' . substr($token, 4), $session, 's', 1060));
    }

    public function testOversizedBodyIsRejectedBeforeTheDatabase(): void
    {
        $response = $this->post(['company' => 'A', 'consent' => '1'], ['CONTENT_LENGTH' => '999999999']);
        self::assertSame(413, $response->status);
        self::assertSame([], $this->rows());
    }

    public function testOnlyDeclaredFieldsAndOptionsAreAccepted(): void
    {
        $extra = ['admin' => '1', 'completed_at' => 'x', 'company' => ['array'], 'kind' => 'zzz', 'tags' => ['x', 'zzz', ['y']]];
        self::assertSame(422, $this->post($extra + ['consent' => '1'])->status);
        $this->post(['_action' => 'autosave', 'pain' => 'ok'] + $extra);
        self::assertEquals(['pain' => 'ok', 'tags' => ['x']], $this->data());
        self::assertSame(422, $this->post(['company' => 'A', 'consent' => 'yes'])->status, 'consent must be the real checkbox');
    }

    public function testLimitsCountCharactersNotBytes(): void
    {
        $ok = ['company' => str_repeat('公', 255), 'pain' => str_repeat('я', 1500), 'consent' => '1'];
        self::assertSame(303, $this->post($ok)->status);
        self::assertSame($ok['company'], $this->data()['company']);
        self::assertSame(422, $this->post(['company' => str_repeat('公', 256)] + $ok)->status);
        self::assertSame(422, $this->post(['pain' => str_repeat('я', 1501)] + $ok)->status);
        $links = array_map(strval(...), range(1, 50));
        $this->post(['links' => $links] + $ok);
        self::assertCount(10, $this->data()['links']);
    }

    public function testNamesAndLanguagesCannotLeaveTheSurveysDirectory(): void
    {
        file_put_contents($this->dir . '/secret.en.md', self::SURVEY);
        foreach (['/../secret/', '/..%2fsecret/', '/%2e%2e/secret/', "/test\0/", '/TEST/', '/test.en/', '/.htaccess', "/test\n"] as $path) {
            self::assertSame(404, $this->get($path)->status, $path);
        }
        foreach (['../../secret', '../en', "en\0", ['en']] as $lang) {
            self::assertStringContainsString('lang="en"', $this->get('/test/', ['lang' => $lang])->body);
        }
    }

    public function testStoredTokensAreHashed(): void
    {
        $this->post(['company' => 'A', 'consent' => '1']);
        self::assertStringNotContainsString(self::TOKEN, json_encode($this->rows()));
    }

    public function testInternalErrorsStayPrivate(): void
    {
        $this->configure(['db' => ['driver' => 'sqlite', 'dsn' => 'sqlite:/nonexistent/secret-path/db.sqlite']]);
        $response = $this->post(['company' => 'A', 'consent' => '1']);
        self::assertSame(503, $response->status);
        self::assertStringNotContainsString('secret-path', $response->body);
    }

    public function testHtaccessCoversPrivateFiles(): void
    {
        $rules = file_get_contents(self::ROOT . '/.htaccess');
        preg_match('/<FilesMatch "\(\?i\)(.+)">/', $rules, $m);
        $names = ['config.php', 'config.local.php', 'demo.en.md', 'brand.json', 'survey.sqlite', 'survey.sqlite-wal',
            'secret.key', 'app.log', '.gitignore', '.env', 'composer.lock', 'phpunit.xml', 'sqlite.sql'];
        foreach ($names as $name) {
            self::assertMatchesRegularExpression('~' . $m[1] . '~i', $name);
        }
        self::assertStringContainsString('RewriteRule ^ index.php [L]', $rules);
        self::assertStringContainsString('denied', file_get_contents(self::ROOT . '/data/.htaccess'));
    }
}
