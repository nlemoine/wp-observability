<?php

declare(strict_types=1);

namespace n5s\WpObservability\Tests\Unit\Component;

use n5s\WpObservability\Component\FileDirs;
use n5s\WpObservability\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FileDirsTest extends TestCase
{
    /** @return iterable<string, array{callable(string): FileDirs}> */
    public static function directories(): iterable
    {
        yield 'plugin directory' => [static fn (string $dir): FileDirs => new FileDirs(pluginDir: $dir)];
        yield 'mu-plugin directory' => [static fn (string $dir): FileDirs => new FileDirs(muPluginDir: $dir)];
        yield 'theme root' => [static fn (string $dir): FileDirs => new FileDirs(themeRoots: ['/srv/www/wp-content/themes', $dir])];
        yield 'content directory' => [static fn (string $dir): FileDirs => new FileDirs(contentDir: $dir)];
        yield 'abspath' => [static fn (string $dir): FileDirs => new FileDirs(abspath: $dir)];
        yield 'real side of a plugin alias' => [static fn (string $dir): FileDirs => new FileDirs(pluginAliases: [$dir => '/srv/www/wp-content/plugins/foo'])];
        yield 'installed side of a plugin alias' => [static fn (string $dir): FileDirs => new FileDirs(pluginAliases: ['/home/dev/foo' => $dir])];
        yield 'vendor directory' => [static fn (string $dir): FileDirs => new FileDirs(vendorDirs: ['/srv/www/vendor', $dir])];
    }

    /** @param callable(string): FileDirs $create */
    #[Test]
    #[DataProvider('directories')]
    public function anEmptyDirectoryIsRejected(callable $create): void
    {
        $this->expectException(InvalidArgumentException::class);

        $create('');
    }

    /** @param callable(string): FileDirs $create */
    #[Test]
    #[DataProvider('directories')]
    public function aTrailingSlashIsRejected(callable $create): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"/srv/www/"');

        $create('/srv/www/');
    }

    /**
     * Backtrace normalizes the frame files only, so such a directory would never match.
     *
     * @param callable(string): FileDirs $create
     */
    #[Test]
    #[DataProvider('directories')]
    public function aBackslashIsRejected(callable $create): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"C:\srv\www"');

        $create('C:\srv\www');
    }

    /** @param callable(string): FileDirs $create */
    #[Test]
    #[DataProvider('directories')]
    public function aNormalizedDirectoryIsAccepted(callable $create): void
    {
        $this->assertInstanceOf(FileDirs::class, $create('/srv/www'));
        $this->assertInstanceOf(FileDirs::class, $create('C:/srv/www'));
    }

    #[Test]
    public function noDirectoryAtAllIsAccepted(): void
    {
        $this->assertEquals(new FileDirs(null, null, [], null, null, [], []), new FileDirs());
    }
}
