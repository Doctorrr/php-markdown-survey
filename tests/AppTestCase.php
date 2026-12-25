<?php

declare(strict_types=1);

namespace MarkSurvey\Tests;

use MarkSurvey\App;
use MarkSurvey\Config;
use MarkSurvey\Http\Request;
use MarkSurvey\Http\Response;
use MarkSurvey\Storage\Database;
use PHPUnit\Framework\TestCase;

/**
 * Runs the whole application against a temporary data directory.
 * TEST_DB_DRIVER, TEST_DB_DSN, TEST_DB_USER and TEST_DB_PASS switch the database.
 */
abstract class AppTestCase extends TestCase
{
    protected const string ROOT = __DIR__ . '/..';
    protected const string TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const string SURVEY = <<<'MD'
        ---
        title: Test survey
        ---
        ## Main
        - [text*] company | Company
        - [email] email | Email
        - [textarea] pain | Pain
        - [select] kind | Kind
          - a: Label A
          - b: Label B
        - [checkboxes] tags | Tags
          - x: Tag X
          - y: Tag Y
        - [urls] links | Links
        - [scale:0-5] score | Score
        - [consent] consent | I agree
        - [consent_invite] invite | Invite me
        # @thanks
        Bye, **friend**
        MD;

    protected string $dir;
    protected Config $config;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/marksurvey-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/surveys', 0700, true);
        file_put_contents($this->dir . '/surveys/test.en.md', self::SURVEY);
        $this->configure();
        $db = $this->db();
        foreach (['responses', 'rate_limits', 'notifications'] as $table) {
            $db->pdo->exec('DELETE FROM ' . $table);
        }
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return; // The test was skipped before setUp() finished.
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    /** @param array<string,mixed> $overrides */
    protected function configure(array $overrides = []): void
    {
        $this->config = new Config(array_replace_recursive(require self::ROOT . '/config.php', [
            'data_dir' => $this->dir,
            'surveys_dir' => $this->dir . '/surveys',
            'db' => [
                'driver' => getenv('TEST_DB_DRIVER') ?: 'sqlite',
                'dsn' => getenv('TEST_DB_DSN') ?: 'sqlite:' . $this->dir . '/test.sqlite',
                'user' => getenv('TEST_DB_USER') ?: null,
                'pass' => getenv('TEST_DB_PASS') ?: null,
            ],
        ], $overrides), realpath(self::ROOT));
    }

    protected function db(): Database
    {
        return Database::connect($this->config);
    }

    /** @param array<string,mixed> $query */
    protected function get(string $path, array $query = []): Response
    {
        return new App($this->config)->handle(new Request('GET', $path, $query));
    }

    /**
     * Opens the form like a browser and posts it with a valid CSRF token.
     *
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $server
     */
    protected function post(array $fields, array $server = [], string $path = '/test/'): Response
    {
        $form = $this->get($path);
        preg_match('/name="_csrf" value="([^"]+)"/', $form->body, $m);
        return $this->rawPost(
            $fields + ['_csrf' => $m[1], '_token' => self::TOKEN],
            ['ms_sid' => $form->sessionCookie],
            $server,
            $path,
        );
    }

    /**
     * @param array<string,mixed> $fields
     * @param array<string,mixed> $cookies
     * @param array<string,mixed> $server
     */
    protected function rawPost(array $fields, array $cookies = [], array $server = [], string $path = '/test/'): Response
    {
        return new App($this->config)->handle(
            new Request('POST', $path, [], $fields, $cookies, $server + ['REMOTE_ADDR' => '203.0.113.5']),
        );
    }

    /** @return list<array<string,mixed>> */
    protected function rows(): array
    {
        return $this->db()->run('SELECT * FROM responses ORDER BY id')->fetchAll();
    }

    /** @return array<string,mixed> */
    protected function data(int $row = 0): array
    {
        return json_decode($this->rows()[$row]['data'], true, 16, JSON_THROW_ON_ERROR);
    }
}
