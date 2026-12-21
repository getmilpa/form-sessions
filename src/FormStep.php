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

use Milpa\Command\Operation;
use Milpa\Forms\OperationFormBinder;

/** A named step backed by the scalar fields understood by milpa/forms. */
final readonly class FormStep
{
    /** @var array<string, string> HTML names and their declared input types. */
    private array $fields;

    /** Reject declarations that would silently lose fields or conflict with form controls. */
    public function __construct(public string $name, public Operation $operation)
    {
        FormFlow::checkName($name);
        $schema = $operation->inputSchema ?? [];
        $properties = $schema['properties'] ?? [];
        $required = $schema['required'] ?? [];
        if (($schema['type'] ?? 'object') !== 'object' || !is_array($properties) || !is_array($required)) {
            throw new \InvalidArgumentException('A step needs an object schema.');
        }
        self::checkRequired($properties, $required);
        $this->fields = self::fields($properties);
        (new OperationFormBinder())->definitionFor($operation);
    }

    /**
     * Every required field must also have a declaration.
     *
     * @param array<mixed> $properties
     * @param array<mixed> $required
     */
    private static function checkRequired(array $properties, array $required): void
    {
        foreach ($required as $field) {
            if (!is_string($field) || !isset($properties[$field])) {
                throw new \InvalidArgumentException('Unknown required field.');
            }
        }
    }

    /**
     * Reserve underscore-prefixed names for navigation and CSRF.
     *
     * @param array<mixed> $properties
     *
     * @return array<string, string>
     */
    private static function fields(array $properties): array
    {
        $fields = [];
        foreach ($properties as $name => $definition) {
            if (!is_string($name) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $name)) {
                throw new \InvalidArgumentException('Invalid field name.');
            }
            $type = is_array($definition) ? ($definition['type'] ?? null) : null;
            if (!in_array($type, ['string', 'integer', 'number', 'boolean'], true)) {
                throw new \InvalidArgumentException('Unsupported field type.');
            }
            $fields[$name] = $type;
        }
        return $fields;
    }

    /**
     * Keep only an exact, finite, UTF-8 form payload. The binder handles field constraints.
     *
     * @param array<mixed> $input
     *
     * @return array<string, scalar>
     */
    public function inputs(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (!isset($this->fields[$key])) {
                throw new FormSessionConflict();
            }
            if (!is_scalar($value) || !self::representable($value, $this->fields[$key])) {
                throw new InvalidFieldValue($this, $key);
            }
            $result[$key] = $value;
        }
        return $result;
    }

    /** Reject values whose conversion by the scalar form binder would lose their range. */
    private static function representable(string|int|float|bool $value, string $type): bool
    {
        if (is_float($value) && !is_finite($value)) {
            return false;
        }
        return self::fitsField($value, $type);
    }

    /** Check text encoding and the range of numeric inputs before conversion. */
    private static function fitsField(string|int|float|bool $value, string $type): bool
    {
        $text = trim((string) $value);
        if (is_string($value) && (!preg_match('//u', $value) || str_contains($value, "\0"))) {
            return false;
        }
        if ($type === 'integer' && preg_match('/\A-?\d+\z/', $text)) {
            return ltrim((string) (int) $text, '-0') === ltrim($text, '-0');
        }
        return $type !== 'number' || !is_numeric($value) || is_finite((float) $value);
    }
}
