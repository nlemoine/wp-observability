<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\PHPStan;

use n5s\WpObservability\Tools\PHPStan\DisallowedWordPressSymbolsRule;
use PHPStan\File\FileHelper;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** @extends RuleTestCase<DisallowedWordPressSymbolsRule> */
final class DisallowedWordPressSymbolsRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DisallowedWordPressSymbolsRule(self::createReflectionProvider(), self::getContainer()->getByType(FileHelper::class));
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [
            __DIR__ . '/../../vendor/szepeviktor/phpstan-wordpress/extension.neon',
            __DIR__ . '/wp-cli.neon',
        ];
    }

    /**
     * The trace model, a ServerTiming class other than ServerTimingEmitter (the exception is the class, not its
     * namespace), Propagation, which builds the browser's trace context without WordPress, and a Spool class other than
     * its two triggers.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideCodeOutsideTheAdapter(): iterable
    {
        yield 'Trace' => ['CoreUsesWordPress.php'];
        yield 'ServerTiming' => ['ServerTimingUsesWordPress.php'];
        yield 'Propagation' => ['PropagationUsesWordPress.php'];
        yield 'Spool' => ['SpoolUsesWordPress.php'];
    }

    #[Test]
    #[DataProvider('provideCodeOutsideTheAdapter')]
    public function coreCodeMayNotTouchWordPress(string $fixture): void
    {
        $this->analyse([__DIR__ . '/../fixtures/phpstan/' . $fixture], [
            ['WordPress function get_option() is only allowed in the adapter.', 11],
            ['A global statement is only allowed in the adapter.', 12],
            ['$GLOBALS is only allowed in the adapter.', 13],
            ['WordPress class WP_Query is only allowed in the adapter.', 14],
            ['WordPress function get_option() is only allowed in the adapter.', 15],
            ['WordPress class WP_Post is only allowed in the adapter.', 16],
            ['WordPress class WP_Post is only allowed in the adapter.', 17],
            ['WordPress class WP_Query is only allowed in the adapter.', 18],
            ['WordPress class WP_Query is only allowed in the adapter.', 19],
            ['WordPress class WP_Block_Supports is only allowed in the adapter.', 20],
        ]);
    }

    /**
     * Symbols of WP-CLI and of php-cli-tools, which it ships with, resolved from their own files: Composer autoloads
     * the classes and php-cli-tools' functions; WP-CLI's function file is loaded through bootstrapFiles in
     * wp-cli.neon, because a RuleTestCase ignores scanFiles. In the trace model, and in a Spool class other than the
     * command.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideWpCliCodeOutsideTheAdapter(): iterable
    {
        yield 'Trace' => ['CoreUsesWpCli.php'];
        yield 'Spool' => ['SpoolUsesWpCli.php'];
    }

    #[Test]
    #[DataProvider('provideWpCliCodeOutsideTheAdapter')]
    public function wpCliCodeOutsideTheAdapterIsReported(string $fixture): void
    {
        $this->analyse([__DIR__ . '/../fixtures/phpstan/' . $fixture], [
            ['WP-CLI class WP_CLI is only allowed in the adapter.', 11],
            ['WP-CLI function WP_CLI\Utils\get_flag_value() is only allowed in the adapter.', 12],
            ['WP-CLI class WP_CLI is only allowed in the adapter.', 13],
            ['WP-CLI function cli\line() is only allowed in the adapter.', 14],
            ['WP-CLI class cli\Colors is only allowed in the adapter.', 15],
        ]);
    }

    /** PHP's own symbols and vendor symbols outside both families: the file check does not match every vendor file. */
    #[Test]
    public function otherSymbolsAreNotReported(): void
    {
        $this->analyse([__DIR__ . '/../fixtures/phpstan/CoreUsesOtherSymbols.php'], []);
    }

    /** @return iterable<string, array{string}> */
    public static function provideAdapterCode(): iterable
    {
        yield 'Collector' => ['CollectorUsesWordPress.php'];
        yield 'Hook' => ['HookUsesWordPress.php'];
    }

    #[Test]
    #[DataProvider('provideAdapterCode')]
    public function theAdapterMay(string $fixture): void
    {
        $this->analyse([__DIR__ . '/../fixtures/phpstan/' . $fixture], []);
    }

    /**
     * The spool's two triggers, the adapter classes of a namespace that is not one: the real classes, which call the cron
     * functions and WP-CLI's class.
     *
     * @return iterable<string, array{string}>
     */
    public static function provideAdapterClasses(): iterable
    {
        yield 'CronScheduler' => ['CronScheduler.php'];
        yield 'FlushCommand' => ['FlushCommand.php'];
    }

    #[Test]
    #[DataProvider('provideAdapterClasses')]
    public function theSpoolsTriggersMay(string $file): void
    {
        $this->analyse([__DIR__ . '/../../src/Spool/' . $file], []);
    }
}
