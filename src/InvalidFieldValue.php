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

use Milpa\Forms\BoundOperationForm;
use Milpa\Forms\OperationFormBinder;

/** Input which cannot safely be passed through scalar coercion. @internal */
final class InvalidFieldValue extends \InvalidArgumentException
{
    /** Retain only the field identity, never the malformed submission. */
    public function __construct(public readonly FormStep $step, private readonly string $field)
    {
        parent::__construct('Invalid field value.');
    }

    /** Redisplay a localized, escaped field error without echoing the rejected data. */
    public function view(FormPage $page, OperationFormBinder $binder): BoundOperationForm
    {
        $blank = $binder->initialView($this->step->operation, [], $page->csrf, $page->locale);
        $message = str_starts_with(strtolower($page->locale), 'es') ? 'Valor no válido.' : 'Invalid value.';
        return new BoundOperationForm(
            $blank->operationName,
            $blank->view,
            $blank->values,
            [$this->field => [$message]],
            $blank->csrfToken,
            $blank->locale,
        );
    }
}
