<?php
declare(strict_types=1);

namespace Crustum\Scheduling\Test\TestCase;

use Cake\TestSuite\TestCase;
use Crustum\Scheduling\CommandBuilder;

class CommandBuilderTest extends TestCase
{
    public function testNormalizeForComparisonUsesStablePhpTokenForCakeCommands(): void
    {
        $command = CommandBuilder::getCakeCommandPrefix() . 'foo bar';

        $normalized = CommandBuilder::normalizeCommandForComparison($command);

        $this->assertSame('php ' . CommandBuilder::getCakeScriptPath() . ' foo bar', $normalized);
        $this->assertStringNotContainsString(PHP_BINARY, $normalized);
    }

    public function testEscapeArgumentOnWindowsHandlesQuotesAndPercents(): void
    {
        if (!CommandBuilder::isWindows()) {
            $this->markTestSkipped('Windows-specific test');
        }

        $this->assertSame('"a\\"b"', CommandBuilder::escapeArgument('a"b'));
        $this->assertSame('^%"PATH"^%', CommandBuilder::escapeArgument('%PATH%'));
        $this->assertSame('"C:\\logs\\\\"', CommandBuilder::escapeArgument('C:\\logs\\'));
        $this->assertSame('""', CommandBuilder::escapeArgument(''));
    }

    public function testNormalizeForComparisonReplacesLocalPhpBinaryInOtherCommands(): void
    {
        $command = CommandBuilder::getPhpBinary() . ' a.php --flag';

        $normalized = CommandBuilder::normalizeCommandForComparison($command);

        $this->assertSame('php a.php --flag', $normalized);
    }
}
