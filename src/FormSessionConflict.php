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

/** Uniform refusal for unknown, expired, out-of-order or consumed drafts. */
final class FormSessionConflict extends \RuntimeException
{
    /** Keep all refusal details private. */
    public function __construct()
    {
        parent::__construct('Form session unavailable.');
    }
}
