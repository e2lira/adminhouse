<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Database\StorableText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text that is looked up or recorded never turns into another stored name, whatever php.ini says.
 */
class StorableTextTest extends TestCase
{
    private int|string $substituteBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->substituteBefore = mb_substitute_character();
    }

    protected function tearDown(): void
    {
        mb_substitute_character($this->substituteBefore);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string|int}> Values of `mbstring.substitute_character`.
     */
    public static function settings(): array
    {
        return ['the default' => [0x3F], 'none' => ['none'], 'long' => ['long']];
    }

    #[DataProvider('settings')]
    public function testBytesThatCannotBeStoredAreMarkedWhateverTheSetting(int|string $setting): void
    {
        mb_substitute_character($setting);

        $this->assertSame("alice\u{FFFD}", StorableText::clean("alice\xFF"));
        $this->assertSame("alice\u{FFFD}x", StorableText::clean("alice\0x"));
        $this->assertSame($setting, mb_substitute_character(), 'The setting is left as it was.');
    }

    public function testTextThatCanBeStoredIsUnchanged(): void
    {
        $this->assertSame(" Ana Pérez? \u{FFFD}\n", StorableText::clean(" Ana Pérez? \u{FFFD}\n"));
        $this->assertSame('', StorableText::clean(''));
    }
}
