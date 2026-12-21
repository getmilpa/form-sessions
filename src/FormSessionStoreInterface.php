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

/** All operations must check absolute expiry and transition atomically within the store. */
interface FormSessionStoreInterface
{
    /** Create a fresh server-generated identity. Never recreate an ID from a submission. */
    public function start(FormFlow $flow, string $ownerScope): FormDraft;

    /** Return only an open draft in this flow and owner scope or throw FormSessionConflict. */
    public function read(string $flowId, string $ownerScope, string $id): FormDraft;

    /**
     * Replace the prefix only if the open revision still matches and return its successor.
     *
     * @param array<string, array<string, scalar>> $steps
     */
    public function save(FormDraft $draft, array $steps): FormDraft;

    /** Durably consume an open revision before returning the exclusive committing record. */
    public function claim(FormDraft $draft): FormDraft;

    /** Settle only the matching claim. An expired or settled claim must never be reopened. */
    public function finish(FormDraft $claim, bool $success): void;
}
