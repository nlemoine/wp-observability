<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Request;

use n5s\WpObservability\Request\Constants;
use n5s\WpObservability\Tests\Support\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ConstantsTest extends TestCase
{
    /** Constant name => the property that reads it, in the order the child process defines them (constructor order). */
    private const array NAMES = [
        'WP_ADMIN' => 'admin',
        'DOING_AJAX' => 'doingAjax',
        'DOING_CRON' => 'doingCron',
        'WP_CLI' => 'cli',
        'XMLRPC_REQUEST' => 'xmlrpc',
        'ALTERNATE_WP_CRON' => 'alternateCron',
    ];

    #[Test]
    public function constantsDefaultToFalseAndReadDefinedValues(): void
    {
        $constants = new Constants();

        $this->assertFalse($constants->admin);
        $this->assertFalse($constants->doingAjax);
        $this->assertFalse($constants->doingCron);
        $this->assertFalse($constants->cli);
        $this->assertFalse($constants->xmlrpc);
        $this->assertFalse($constants->alternateCron);
        $this->assertNull($constants->environmentType);
        // Nothing WordPress is defined in the unit process: everything reads false.
        $this->assertEquals(new Constants(), Constants::createFromDefined());
    }

    /**
     * define() cannot be undone, so the constants are defined in a child PHP process that loads the
     * Composer autoloader only. Not #[RunInSeparateProcess]: its child loads the configured bootstrap,
     * and under Mantle WordPress's PHP 8.5 deprecations on stderr fail the test. The child defines the
     * constants one at a time and snapshots after each define, so every constant is pinned to its own
     * property: a swapped or duplicated name changes which property turns true at that step.
     */
    #[Test]
    public function everyDefinedConstantIsRead(): void
    {
        $script = \sprintf(
            'require $argv[1]; $seen = []; foreach (array_slice($argv, 2) as $name) { define($name, true); $seen[] = %s::createFromDefined(); } echo json_encode($seen);',
            Constants::class,
        );
        // -n: no php.ini, so a host setting (Xdebug's start_with_request) cannot interfere; a failing
        // child's stderr is the assertion message.
        $command = [\PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 3) . '/vendor/autoload.php', ...\array_keys(self::NAMES)];
        [$exitCode, $output, $errors] = Process::run($command);

        $this->assertSame(0, $exitCode, $errors);
        $seen = \json_decode($output, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertIsArray($seen);
        $this->assertCount(\count(self::NAMES), $seen);
        $properties = \array_values(self::NAMES);
        foreach (\array_keys(self::NAMES) as $i => $name) {
            $this->assertIsArray($seen[$i]);
            $this->assertSame(\array_slice($properties, 0, $i + 1), \array_keys(\array_filter($seen[$i])), 'after defining ' . $name);
        }
        $this->assertSame(\array_fill_keys($properties, true) + ['environmentType' => null], $seen[\count($seen) - 1]);
    }

    /**
     * The readers decide what is defined and what it holds: each constant is read by its own name, one at a time, as
     * everyDefinedConstantIsRead() proves with the real ones in a child process.
     */
    #[Test]
    public function everyConstantIsReadThroughTheReaders(): void
    {
        $properties = \array_values(self::NAMES);
        foreach (\array_keys(self::NAMES) as $i => $name) {
            $constants = \array_fill_keys(\array_slice(\array_keys(self::NAMES), 0, $i + 1), true);

            $read = (array) $this->createFromReaders($constants);

            $this->assertSame(\array_slice($properties, 0, $i + 1), \array_keys(\array_filter($read)), 'after defining ' . $name);
        }
    }

    /** @return iterable<string, array{string, string, mixed, bool}> the constant, its property, its value, whether it reads true */
    public static function flags(): iterable
    {
        $values = [
            'true' => [true, true],
            'false' => [false, false],
            'one' => [1, true],
            'zero' => [0, false],
            'a string' => ['1', true],
            'an empty string' => ['', false],
            'null' => [null, false],
        ];
        foreach (self::NAMES as $name => $property) {
            foreach ($values as $label => [$value, $expected]) {
                yield $name . ', ' . $label => [$name, $property, $value, $expected];
            }
        }
    }

    /** A flag is a defined constant whose value is truthy, as (bool) constant() reads it, for each of the six. */
    #[Test]
    #[DataProvider('flags')]
    public function aFlagIsADefinedConstantWithATruthyValue(string $name, string $property, mixed $value, bool $expected): void
    {
        $this->assertSame($expected, ((array) $this->createFromReaders([$name => $value]))[$property]);
    }

    /** constant() is never asked for a constant defined() says is not defined: it would throw for it. */
    #[Test]
    public function anUndefinedConstantIsNeverRead(): void
    {
        $asked = [];
        $constants = Constants::createFromDefined(
            static fn (string $name): bool => $name === 'WP_ADMIN',
            static function (string $name) use (&$asked): bool {
                $asked[] = $name;

                return true;
            },
        );

        $this->assertSame(['WP_ADMIN'], $asked);
        $this->assertEquals(new Constants(admin: true), $constants);
    }

    /** @return iterable<string, array{array<string, mixed>, ?string}> the constants, the environment type read */
    public static function environmentTypesThroughTheReaders(): iterable
    {
        yield 'defined' => [['WP_ENVIRONMENT_TYPE' => 'staging'], 'staging'];
        yield 'undefined' => [[], null];
        yield 'empty' => [['WP_ENVIRONMENT_TYPE' => ''], ''];
        yield 'any string, kept as given' => [['WP_ENVIRONMENT_TYPE' => ' Staging '], ' Staging '];
        yield 'not a string' => [['WP_ENVIRONMENT_TYPE' => 1], null];
        yield 'true' => [['WP_ENVIRONMENT_TYPE' => true], null];
    }

    /**
     * @param array<string, mixed> $constants
     */
    #[Test]
    #[DataProvider('environmentTypesThroughTheReaders')]
    public function theEnvironmentTypeIsReadThroughTheReaders(array $constants, ?string $expected): void
    {
        $this->assertSame($expected, $this->createFromReaders($constants)->environmentType);
    }

    /** @param array<string, mixed> $constants by name */
    private function createFromReaders(array $constants): Constants
    {
        return Constants::createFromDefined(
            static fn (string $name): bool => \array_key_exists($name, $constants),
            static fn (string $name): mixed => \array_key_exists($name, $constants) ? $constants[$name] : throw new \LogicException($name . ' is not defined.'),
        );
    }

    /** @return iterable<string, array{?string, ?string}> the PHP expression the constant is defined to, none for undefined; the value read */
    public static function environmentTypes(): iterable
    {
        yield 'defined' => ["'staging'", 'staging'];
        yield 'undefined' => [null, null];
        yield 'empty' => ["''", ''];
        yield 'any string, kept as given' => ["' Staging '", ' Staging '];
        yield 'not a string' => ['1', null];
        yield 'true' => ['true', null];
    }

    /** WP_ENVIRONMENT_TYPE as defined in a child process: a string as it is, for ResourceInfo to judge; anything else none. */
    #[Test]
    #[DataProvider('environmentTypes')]
    public function theEnvironmentTypeIsTheConstantsStringValue(?string $definition, ?string $expected): void
    {
        $define = $definition === null ? '' : \sprintf("define('WP_ENVIRONMENT_TYPE', %s);", $definition);
        $script = \sprintf('require $argv[1]; %s echo json_encode(%s::createFromDefined()->environmentType);', $define, Constants::class);
        [$exitCode, $output, $errors] = Process::run([\PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-r', $script, \dirname(__DIR__, 3) . '/vendor/autoload.php']);

        $this->assertSame(0, $exitCode, $errors);
        $this->assertSame($expected, \json_decode($output, false, 512, \JSON_THROW_ON_ERROR));
    }
}
