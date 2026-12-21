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

use Milpa\Command\Operation;
use Milpa\FormSessions\FormDraft;
use Milpa\FormSessions\FormFlow;
use Milpa\FormSessions\FormSessionConflict;
use Milpa\FormSessions\FormStep;
use Milpa\FormSessions\InvalidFieldValue;
use PHPUnit\Framework\Attributes\DataProvider;

/** Boundary cases for producer declarations and supported HTML inputs. */
final class DefinitionTest extends WebCase
{
    /**
     * Cover empty, reserved, ambiguous and oversized names.
     *
     * @return iterable<string, array{string}>
     */
    public static function badNames(): iterable
    {
        foreach (['', '1a', 'UP', 'A', 'a b', ' ', "a\n", "a\0", '@commit', '_draft', 'a.b', 'a/b', str_repeat('a', 49)] as $i => $bad) {
            yield 'case ' . $i => [$bad];
        }
    }

    /** Step identifiers cannot overlap the control namespace. */
    #[DataProvider('badNames')]
    public function testRejectsBadStepName(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::step($name, 'a', ['type' => 'string']);
    }

    /** Flow identifiers obey the same stable naming rule. */
    #[DataProvider('badNames')]
    public function testRejectsBadFlowName(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::flow(id: $name);
    }

    /**
     * Consider both sides of each permitted budget.
     *
     * @return iterable<string, array{int, int}>
     */
    public static function outsideBudget(): iterable
    {
        yield 'too short' => [0, 256];
        yield 'too long' => [86401, 256];
        yield 'too small' => [1, 255];
        yield 'too large' => [1, 262145];
    }

    /** Validate bounds when declaring the flow. */
    #[DataProvider('outsideBudget')]
    public function testBoundsAreEnforced(int $ttl, int $bytes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FormFlow('apply', [self::step('a', 'b', ['type' => 'boolean'])], $ttl, $bytes);
    }

    /** Exercise both ends of the supported ranges. */
    public function testAcceptsBoundaryLimitsAndNames(): void
    {
        $steps = [];
        $op = new Operation('empty', 'No fields', self::unused(...));
        for ($i = 1; $i <= 32; $i++) {
            $steps[] = new FormStep('x_-' . $i, $op);
        }
        $max = new FormFlow(str_repeat('f', 48), $steps, 86400, 262144);
        $min = new FormFlow('x', [$steps[0]], 1, 256);
        self::assertSame($steps[31], $max->step('x_-32'));
        self::assertSame($steps[0], $min->step('x_-1'));
    }

    /** The unit of work needs at least one step. */
    public function testRejectsEmptyFlow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FormFlow('empty', []);
    }

    /** Keep duplicate names observable in the constructor input. */
    public function testRejectsDuplicateNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FormFlow('duplicate', [self::flow()->step('plan'), self::flow()->step('plan')]);
    }

    /** Distinct names still count towards the size limit. */
    public function testRejectsExcessSteps(): void
    {
        $steps = [];
        for ($i = 0; $i <= 32; $i++) {
            $steps[] = self::step('step' . $i, 'a', ['type' => 'string']);
        }
        $this->expectException(\InvalidArgumentException::class);
        new FormFlow('many', $steps);
    }

    /** Check the runtime list contract at a dynamic call boundary. */
    public function testRejectsAssociativeInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionClass(FormFlow::class))->newInstance('map', ['a' => self::flow()->step('who')]);
    }

    /** Only a declared name can select a schema. */
    public function testNamesOutsideTheDeclaredFlowNeverResolve(): void
    {
        $this->expectException(FormSessionConflict::class);
        self::flow()->step('other');
    }

    /** An incompatible stored order cannot be reinterpreted as a valid prefix. */
    public function testRejectsReorderedStoredSteps(): void
    {
        $old = $this->store->start(self::flow(), 'scope');
        $this->expectException(FormSessionConflict::class);
        self::flow()->next($old->revision('open', ['plan' => ['count' => 1]]));
    }

    /**
     * Include property shapes that the underlying parser would skip.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badSchema(): iterable
    {
        yield 'wrong root' => [['type' => 'array']];
        yield 'nameless property' => [['properties' => [0 => ['type' => 'string']]]];
        yield 'missing required field' => [['required' => ['removed']]];
        yield 'required shape' => [['required' => 'name']];
        yield 'properties shape' => [['properties' => 12]];
        yield 'unsupported' => [['properties' => ['a' => ['type' => 'array']]]];
        yield 'without type' => [['properties' => ['a' => []]]];
        foreach (['_draft', '_step', '_csrf', '_token', 'b[]', 'a.b', 'a b', str_repeat('a', 65)] as $field) {
            yield $field => [['properties' => [$field => ['type' => 'string']]]];
        }
    }

    /**
     * Reject declarations with no faithful form representation.
     *
     * @param array<string, mixed> $schema
     */
    #[DataProvider('badSchema')]
    public function testRejectsUnbindableDeclarations(array $schema): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FormStep('one', new Operation('a', 'test', self::unused(...), $schema));
    }

    /**
     * Cover shaped values and numeric overflow at both ends.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function nonFormValues(): iterable
    {
        yield 'array' => [['other']];
        yield 'object' => [new \stdClass()];
        yield 'null' => [null];
        yield 'not utf8' => ["\xff"];
        yield 'null byte' => ["\0"];
        yield 'infinite' => [INF];
        yield 'not numeric' => [NAN];
        yield 'too big' => ['9223372036854775808'];
        yield 'too small' => ['-9223372036854775809'];
    }

    /** Inputs must survive a round trip through storage. */
    #[DataProvider('nonFormValues')]
    public function testRefusesLossyInputs(mixed $value): void
    {
        $this->expectException(InvalidFieldValue::class);
        self::flow()->step('plan')->inputs(['count' => $value]);
    }

    /** Valid raw values retain their representation until binding. */
    public function testRawValuesPreserveTypesAndLeadingZeroes(): void
    {
        $step = self::flow()->step('plan');
        foreach (['000', '0004', '-0', '-007', PHP_INT_MAX, PHP_INT_MIN] as $value) {
            self::assertSame(['count' => $value], $step->inputs(['count' => $value]));
        }
        self::assertSame('{"step":{"answer":4.0}}', FormDraft::encode(['step' => ['answer' => 4.0]]));
    }
}
