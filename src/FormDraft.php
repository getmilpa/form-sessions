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

/** Immutable snapshot used in conditional writes. Keep this value on the server. */
final readonly class FormDraft
{
    /**
     * Hydrate a store record. Only open records keep the submitted inputs.
     *
     * @param array<string, array<string, scalar>> $steps
     */
    public function __construct(
        public string $id,
        public string $flowId,
        public string $ownerHash,
        public int $expiresAt,
        public string $token,
        public array $steps = [],
        public string $state = 'open',
    ) {
    }

    /**
     * Issue a fresh revision of this draft without extending its lifetime.
     *
     * @param array<string, array<string, scalar>> $steps
     */
    public function revision(string $state, array $steps = []): self
    {
        return new self(
            $this->id,
            $this->flowId,
            $this->ownerHash,
            $this->expiresAt,
            bin2hex(random_bytes(16)),
            $steps,
            $state,
        );
    }

    /**
     * Measure and persist the same representation, preserving fractional value types.
     *
     * @param array<string, array<string, scalar>> $steps
     */
    public static function encode(array $steps): string
    {
        return json_encode($steps, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    }
}
