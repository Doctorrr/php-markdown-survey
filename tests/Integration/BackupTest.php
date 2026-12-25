<?php

declare(strict_types=1);

namespace MarkSurvey\Tests\Integration;

use MarkSurvey\Storage\Backup;
use MarkSurvey\Tests\AppTestCase;

final class BackupTest extends AppTestCase
{
    protected function setUp(): void
    {
        if ((getenv('TEST_DB_DRIVER') ?: 'sqlite') !== 'sqlite') {
            self::markTestSkipped('SQLite only');
        }
        parent::setUp();
    }

    public function testBothMethodsIncludeTheLatestWrites(): void
    {
        $this->post(['company' => 'Acme', 'consent' => '1']);
        $backup = new Backup($this->db()->pdo, $this->dir . '/test.sqlite', $this->dir . "/back'ups");
        foreach (['vacuum' => false, 'copy' => true] as $method => $force) {
            $result = $backup->create($force);
            self::assertSame($method, $result['method']);
            $copy = new \PDO('sqlite:' . $result['file']);
            self::assertSame(1, (int) $copy->query('SELECT COUNT(*) FROM responses')->fetchColumn());
            self::assertSame(0600, fileperms($result['file']) & 0777);
        }
    }

    public function testPruneDeletesOnlyOldBackups(): void
    {
        $dir = $this->dir . '/backups';
        $backup = new Backup($this->db()->pdo, $this->dir . '/test.sqlite', $dir);
        $old = $backup->create()['file'];
        $new = $backup->create()['file'];
        touch($old, time() - 20 * 86400);
        touch($dir . '/notes.txt', time() - 90 * 86400);
        self::assertSame(1, $backup->prune(14, time()));
        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);
        self::assertFileExists($dir . '/notes.txt');
    }
}
