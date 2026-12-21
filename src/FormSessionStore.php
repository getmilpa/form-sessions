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

use Psr\Clock\ClockInterface;

/** Shared transition rules. Each adapter supplies a single exclusive section and storage primitives. */
abstract class FormSessionStore implements FormSessionStoreInterface
{
    /** Bound the total number of drafts and terminal records. */
    public function __construct(protected readonly ClockInterface $clock, private readonly int $capacity = 1024)
    {
        if ($capacity < 1 || $capacity > 100000) {
            throw new \InvalidArgumentException('Capacity must be between 1 and 100000 records.');
        }
    }

    /** Store a digest of the server-provided identity instead of a session cookie. */
    private static function owner(string $scope): string
    {
        if ($scope === '' || strlen($scope) > 256 || trim($scope) !== $scope || preg_match('/[\x00-\x1f\x7f]/', $scope)) {
            throw new FormSessionConflict();
        }
        return hash('sha256', $scope);
    }

    /** Start a draft with a fresh ID, revision and fixed deadline. */
    final public function start(FormFlow $flow, string $ownerScope): FormDraft
    {
        $owner = self::owner($ownerScope);
        return $this->atomic(function (int $now) use ($flow, $owner): ?FormDraft {
            if ($this->countRecords() >= $this->capacity) {
                return null;
            }
            $id = bin2hex(random_bytes(16));
            $draft = new FormDraft($id, $flow->id, $owner, $now + $flow->ttlSeconds, bin2hex(random_bytes(16)));
            $this->insert($draft);
            return $draft;
        }) ?? throw new FormSessionConflict();
    }

    /** Apply the same refusal to all absent, foreign or closed records. */
    final public function read(string $flowId, string $ownerScope, string $id): FormDraft
    {
        $owner = self::owner($ownerScope);
        if (!preg_match('/\A[0-9a-f]{32}\z/', $id)) {
            throw new FormSessionConflict();
        }
        $draft = $this->atomic(fn (): ?FormDraft => $this->lookup($id));
        if ($draft === null || $draft->flowId !== $flowId || $draft->ownerHash !== $owner || $draft->state !== 'open') {
            throw new FormSessionConflict();
        }
        return $draft;
    }

    /**
     * Advance the revision only after the handler validates the replacement prefix.
     *
     * @param array<string, array<string, scalar>> $steps
     */
    final public function save(FormDraft $draft, array $steps): FormDraft
    {
        return $this->exchange($draft, 'open', $draft->revision('open', $steps)) ?? throw new FormSessionConflict();
    }

    /** Remove the stored payload and commit the reservation before any business effect. */
    final public function claim(FormDraft $draft): FormDraft
    {
        return $this->exchange($draft, 'open', $draft->revision('committing')) ?? throw new FormSessionConflict();
    }

    /** Mark the outcome without recreating an expired claim or changing a terminal one. */
    final public function finish(FormDraft $claim, bool $success): void
    {
        $this->exchange($claim, 'committing', $claim->revision($success ? 'committed' : 'failed'));
    }

    /** Compare the entire snapshot under the lock, including scope, revision, payload and status. */
    private function exchange(FormDraft $expected, string $from, FormDraft $next): ?FormDraft
    {
        return $this->atomic(function () use ($expected, $from, $next): ?FormDraft {
            $stored = $this->lookup($expected->id);
            if ($stored === null || $stored->state !== $from || get_object_vars($stored) !== get_object_vars($expected)) {
                return null;
            }
            $this->update($next);
            return $next;
        });
    }

    /**
     * Obtain exclusive access, read the clock, purge expired entries, then run and commit the operation.
     * A null result still commits the purge.
     *
     * @param \Closure(int): ?FormDraft $operation
     */
    abstract protected function atomic(\Closure $operation): ?FormDraft;

    /** Count entries remaining after the purge. */
    abstract protected function countRecords(): int;

    /** Read by opaque ID while holding the lock. */
    abstract protected function lookup(string $id): ?FormDraft;

    /** Insert without replacing an existing ID. */
    abstract protected function insert(FormDraft $draft): void;

    /** Write a checked replacement under the same lock. */
    abstract protected function update(FormDraft $draft): void;
}
