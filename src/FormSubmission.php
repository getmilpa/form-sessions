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

use Psr\Http\Message\ServerRequestInterface;

/** Parsed navigation controls. All data outside the current step is refused. @internal */
final readonly class FormSubmission
{
    /**
     * Separate the revision marker from the submitted fields.
     *
     * @param array<mixed> $fields
     */
    private function __construct(
        public string $id,
        private string $token,
        public string $step,
        private array $fields,
    ) {
    }

    /** Use only a parsed form body. Neither query parameters nor request attributes supply answers. */
    public static function parse(ServerRequestInterface $request): self
    {
        $data = $request->getParsedBody();
        if (!is_array($data)) {
            throw new FormSessionConflict();
        }
        foreach (['_draft', '_token', '_step'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                throw new FormSessionConflict();
            }
        }
        $fields = array_diff_key($data, array_flip(['_draft', '_token', '_step', '_csrf']));
        return new self($data['_draft'], $data['_token'], $data['_step'], $fields);
    }

    /**
     * Use the server prefix exclusively, replacing the selected step and dropping any suffix.
     *
     * @return array<string, array<string, scalar>>
     */
    public function candidate(FormFlow $flow, FormDraft $draft): array
    {
        if (!hash_equals($draft->token, $this->token)) {
            throw new FormSessionConflict();
        }
        $steps = $flow->prefix($draft, $this->step);
        if ($this->step === '@commit') {
            if ($this->fields !== []) {
                throw new FormSessionConflict();
            }
            return $steps;
        }
        $steps[$this->step] = $flow->step($this->step)->inputs($this->fields);
        return $steps;
    }
}
