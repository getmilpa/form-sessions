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

/** An immutable declaration of the ordered steps, retention period and encoded size limit. */
final readonly class FormFlow
{
    /** @var array<string, FormStep> Key order is the only legal order of completion. */
    private array $steps;

    /**
     * Validate the list before any draft can be created.
     *
     * @param list<FormStep> $steps
     */
    public function __construct(
        public string $id,
        array $steps,
        public int $ttlSeconds = 1800,
        public int $maxBytes = 65536,
    ) {
        self::checkName($id);
        if ($steps === [] || count($steps) > 32) {
            throw new \InvalidArgumentException('Expected an ordered list of 1 to 32 steps.');
        }
        if ($ttlSeconds < 1 || $ttlSeconds > 86400 || $maxBytes < 256 || $maxBytes > 262144) {
            throw new \InvalidArgumentException('Invalid draft lifetime or byte budget.');
        }
        $this->steps = self::index($steps);
    }

    /**
     * Build the index from a list to catch duplicates before a map could collapse them.
     *
     * @param array<mixed> $steps
     *
     * @return array<string, FormStep>
     */
    private static function index(array $steps): array
    {
        if (!array_is_list($steps)) {
            throw new \InvalidArgumentException('Expected a list of steps.');
        }
        $byName = [];
        foreach ($steps as $step) {
            if (!$step instanceof FormStep || isset($byName[$step->name])) {
                throw new \InvalidArgumentException('Each step must have a distinct name.');
            }
            $byName[$step->name] = $step;
        }
        return $byName;
    }

    /** Validate both flow IDs and step names. */
    public static function checkName(string $name): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{0,47}\z/', $name)) {
            throw new \InvalidArgumentException('Invalid flow or step name.');
        }
    }

    /** Resolve a named step independently of client order. */
    public function step(string $name): FormStep
    {
        return $this->steps[$name] ?? throw new FormSessionConflict();
    }

    /** Return the first incomplete step or the separate confirmation action. */
    public function next(FormDraft $draft): string
    {
        $done = array_keys($draft->steps);
        $names = array_keys($this->steps);
        if ($done !== array_slice($names, 0, count($done))) {
            throw new FormSessionConflict();
        }
        return $names[count($done)] ?? '@commit';
    }

    /**
     * Permit only the frontier or an earlier step. Replacing a step drops its old suffix.
     *
     * @return array<string, array<string, scalar>>
     */
    public function prefix(FormDraft $draft, string $step): array
    {
        if ($step === $this->next($draft)) {
            return $draft->steps;
        }
        $position = array_search($step, array_keys($draft->steps), true);
        if ($position === false) {
            throw new FormSessionConflict();
        }
        return array_slice($draft->steps, 0, $position, true);
    }
}
