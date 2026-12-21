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

namespace Milpa\FormSessions;

use PDO;
use Psr\Clock\ClockInterface;

/** Lazy SQLite store for independent PHP processes on a shared local filesystem. */
final class SqliteFormSessionStore extends FormSessionStore
{
    private ?PDO $pdo = null;

    /** Supply an absolute database path in a private directory and a shared clock policy. */
    public function __construct(
        private readonly string $path,
        ClockInterface $clock,
        int $capacity = 1024,
        private readonly int $busyTimeoutMs = 5000,
    ) {
        parent::__construct($clock, $capacity);
        if (!str_starts_with($path, '/') || trim($path) !== $path || preg_match('~[\x00-\x1f\x7f]|//|/\.\.?(?:/|$)|/$~D', $path)) {
            throw new \InvalidArgumentException('Expected an absolute path to a SQLite file.');
        }
        if ($busyTimeoutMs < 1 || $busyTimeoutMs > 60000) {
            throw new \InvalidArgumentException('Busy timeout must be between 1 and 60000 ms.');
        }
    }

    /** Open the local database only for an opted-in request. */
    private function connection(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        $db = new PDO('sqlite:' . $this->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);
        if (self::scalar($db, 'PRAGMA journal_mode = WAL') !== 'wal') {
            throw new \RuntimeException('WAL mode is required.');
        }
        $db->exec('PRAGMA synchronous = FULL');
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS milpa_form_sessions (
                id TEXT PRIMARY KEY NOT NULL,
                flow_id TEXT NOT NULL,
                owner_hash TEXT NOT NULL,
                expires_at INTEGER NOT NULL CHECK(typeof(expires_at) = 'integer'),
                token TEXT NOT NULL,
                payload TEXT NOT NULL,
                state TEXT NOT NULL CHECK(state IN ('open', 'committing', 'committed', 'failed'))
            ) WITHOUT ROWID
            SQL);
        $db->exec('CREATE INDEX IF NOT EXISTS milpa_form_expiry ON milpa_form_sessions(expires_at)');
        return $this->pdo = $db;
    }

    /** Serialize all state checks and publish the new revision before returning to the caller. */
    protected function atomic(\Closure $operation): ?FormDraft
    {
        $db = $this->connection();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $now = $this->clock->now()->getTimestamp();
            $db->prepare('DELETE FROM milpa_form_sessions WHERE expires_at <= ?')->execute([$now]);
            $result = $operation($now);
            $db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->pdo = null;
            // A trigger may already have rolled back the transaction.
            try {
                $db->exec('ROLLBACK');
            } catch (\PDOException) {
                // Discard the handle and preserve the original exception.
            }
            throw $error;
        }
    }

    /** Read a single value with PDO exceptions enabled. */
    private static function scalar(PDO $db, string $sql): mixed
    {
        $statement = $db->prepare($sql);
        $statement->execute();
        return $statement->fetchColumn();
    }

    /** Count live drafts and retained outcomes inside the same write transaction. */
    protected function countRecords(): int
    {
        return (int) self::scalar($this->connection(), 'SELECT COUNT(*) FROM milpa_form_sessions');
    }

    /** Read exactly one revision, failing closed on corrupt JSON. */
    protected function lookup(string $id): ?FormDraft
    {
        $statement = $this->connection()->prepare('SELECT * FROM milpa_form_sessions WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return new FormDraft(
            $row['id'],
            $row['flow_id'],
            $row['owner_hash'],
            $row['expires_at'],
            $row['token'],
            json_decode($row['payload'], true, 8, JSON_THROW_ON_ERROR),
            $row['state'],
        );
    }

    /** Rely on the primary key for insert-only creation. */
    protected function insert(FormDraft $draft): void
    {
        $statement = $this->connection()->prepare(<<<'SQL'
            INSERT INTO milpa_form_sessions (id, flow_id, owner_hash, expires_at, token, payload, state)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            SQL);
        $statement->execute([
            $draft->id, $draft->flowId, $draft->ownerHash, $draft->expiresAt,
            $draft->token, FormDraft::encode($draft->steps), $draft->state,
        ]);
        self::checkWrite($statement);
    }

    /** Change only the mutable columns of the locked row. */
    protected function update(FormDraft $draft): void
    {
        $statement = $this->connection()->prepare(
            'UPDATE milpa_form_sessions SET token = ?, payload = ?, state = ? WHERE id = ?',
        );
        $statement->execute([$draft->token, FormDraft::encode($draft->steps), $draft->state, $draft->id]);
        self::checkWrite($statement);
    }

    /** Never report success for an ignored insertion or reservation. */
    private static function checkWrite(\PDOStatement $statement): void
    {
        if ($statement->rowCount() !== 1) {
            throw new \RuntimeException('Could not persist the draft.');
        }
    }
}
