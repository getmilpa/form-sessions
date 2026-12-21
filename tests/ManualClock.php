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

use Psr\Clock\ClockInterface;

/** Fixed clock that advances only when the test says so. */
final class ManualClock implements ClockInterface
{
    public int $second = 1700000000;

    /** Read the current whole second. */
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->second);
    }
}
