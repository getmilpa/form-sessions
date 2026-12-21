<?php

/**
 * This file is part of milpa/form-sessions.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/form-sessions
 */

declare(strict_types=1);

namespace Milpa\FormSessions\Tests;

use Milpa\FormSessions\FormSessionConflict;
use Milpa\FormSessions\FormSessionStoreInterface;
use Milpa\FormSessions\InMemoryFormSessionStore;
use Milpa\FormSessions\SqliteFormSessionStore;

/** Private test directory with deterministic cleanup of all SQLite side files. */
abstract class StorageCase extends WebCase
{
    protected string $dir;
    protected string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/forms-' . bin2hex(random_bytes(12));
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/drafts.sqlite';
    }

    protected function tearDown(): void
    {
        unset($this->handler, $this->store);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * Use the same contract tests with both stores.
     *
     * @return iterable<string, array{bool}>
     */
    public static function adapters(): iterable
    {
        yield 'memory' => [false];
        yield 'sqlite' => [true];
    }

    protected function adapter(bool $sqlite, int $capacity = 4): FormSessionStoreInterface
    {
        return $sqlite
            ? new SqliteFormSessionStore($this->path, $this->time, $capacity)
            : new InMemoryFormSessionStore($this->time, $capacity);
    }

    /** @param callable(): mixed $run */
    protected static function refused(callable $run): void
    {
        try {
            $run();
            self::fail('Expected a draft conflict.');
        } catch (FormSessionConflict $error) {
            self::assertSame('Form session unavailable.', $error->getMessage());
        }
    }
}
