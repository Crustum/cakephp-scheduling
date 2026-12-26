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

    public function testNormalizeForComparisonReplacesLocalPhpBinaryInOtherCommands(): void
    {
        $command = CommandBuilder::getPhpBinary() . ' a.php --flag';

        $normalized = CommandBuilder::normalizeCommandForComparison($command);

        $this->assertSame('php a.php --flag', $normalized);
    }
}
