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

/** Process-local drafts for a single worker or a test. Share a SQLite file across workers. */
final class InMemoryFormSessionStore extends FormSessionStore
{
    /** @var array<string, FormDraft> Entries owned by this instance. */
    private array $records = [];

    /** Purge against one clock reading and run a synchronous operation with no user callback. */
    protected function atomic(\Closure $operation): ?FormDraft
    {
        $now = $this->clock->now()->getTimestamp();
        foreach ($this->records as $id => $draft) {
            if ($draft->expiresAt <= $now) {
                unset($this->records[$id]);
            }
        }
        return $operation($now);
    }

    /** Count the records retained by this worker. */
    protected function countRecords(): int
    {
        return count($this->records);
    }

    /** Find a snapshot by draft ID. */
    protected function lookup(string $id): ?FormDraft
    {
        return $this->records[$id] ?? null;
    }

    /** Avoid overwriting a live record even on an ID collision. */
    protected function insert(FormDraft $draft): void
    {
        if (isset($this->records[$draft->id])) {
            throw new FormSessionConflict();
        }
        $this->update($draft);
    }

    /** Retain only the new snapshot. */
    protected function update(FormDraft $draft): void
    {
        $this->records[$draft->id] = $draft;
    }
}
