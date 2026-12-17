<?php

declare(strict_types=1);

namespace Doctrine\Tests\Common\Lexer;

use Doctrine\Common\Lexer\AbstractLexer;
use Doctrine\Common\Lexer\Token;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;
use function assert;
use function count;
use function function_exists;
use function getrusage;
use function is_int;
use function is_numeric;
use function setlocale;
use function sort;
use function str_repeat;

use const LC_ALL;

class AbstractLexerTest extends TestCase
{
    private ConcreteLexer $concreteLexer;

    public function setUp(): void
    {
        $this->concreteLexer = new ConcreteLexer();
    }

    public function tearDown(): void
    {
        setlocale(LC_ALL, null);
    }

    /** @phpstan-return list<array{string, list<Token<string, string|int>>}> */
    public static function dataProvider(): array
    {
        return [
            [
                'price=10',
                [
                    new Token('price', 'string', 0),
                    new Token('=', 'operator', 5),
                    new Token(10, 'int', 6),
                ],
            ],
        ];
    }

    public function testResetPeek(): void
    {
        $expectedTokens = [
            new Token('price', 'string', 0),
            new Token('=', 'operator', 5),
            new Token(10, 'int', 6),
        ];

        $this->concreteLexer->setInput('price=10');

        $this->assertEquals($expectedTokens[0], $this->concreteLexer->peek());
        $this->assertEquals($expectedTokens[1], $this->concreteLexer->peek());
        $this->concreteLexer->resetPeek();
        $this->assertEquals($expectedTokens[0], $this->concreteLexer->peek());
    }

    public function testResetPositionClearsPendingPeek(): void
    {
        $this->concreteLexer->setInput('price=10');
        $this->assertEquals(new Token('price', 'string', 0), $this->concreteLexer->peek());

        $this->concreteLexer->resetPosition(5);

        $this->assertEquals(new Token('=', 'operator', 5), $this->concreteLexer->peek());
        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertEquals(new Token('=', 'operator', 5), $this->concreteLexer->lookahead);
    }

    public function testResetPosition(): void
    {
        $expectedTokens = [
            new Token('price', 'string', 0),
            new Token('=', 'operator', 5),
            new Token(10, 'int', 6),
        ];

        $this->concreteLexer->setInput('price=10');
        $this->assertNull($this->concreteLexer->lookahead);

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertEquals($expectedTokens[0], $this->concreteLexer->lookahead);

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertEquals($expectedTokens[1], $this->concreteLexer->lookahead);

        $this->concreteLexer->resetPosition(0);

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertEquals($expectedTokens[0], $this->concreteLexer->lookahead);
    }

    /**
     * @see https://github.com/doctrine/lexer/issues/53
     *
     * resetPosition() takes a character offset, not a token index. The input
     * below has multi-character tokens, so the second token's offset (6)
     * differs from its index (1).
     */
    public function testResetPositionByTokenPosition(): void
    {
        $this->concreteLexer->setInput('price=10');

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertTrue($this->concreteLexer->moveNext());

        $target = $this->concreteLexer->lookahead;
        $this->assertSame('=', $target->value);
        $this->assertSame(5, $target->position);

        // Move the cursor past the index that used to coincide with the target.
        $remainingTokens = 0;
        while ($this->concreteLexer->moveNext()) {
            $remainingTokens++;
        }

        $this->assertSame(1, $remainingTokens);
        $this->assertNull($this->concreteLexer->lookahead);

        $this->concreteLexer->resetPosition($target->position);

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->assertEquals($target, $this->concreteLexer->lookahead);
    }

    public function testResetPositionPastTheLastToken(): void
    {
        $this->concreteLexer->setInput('price=10');

        $tokenCount = 0;
        while ($this->concreteLexer->moveNext()) {
            $tokenCount++;
        }

        $this->assertSame(3, $tokenCount);

        // No token starts at or after this offset, so the lexer lands at the end.
        $this->concreteLexer->resetPosition(99);

        $this->assertFalse($this->concreteLexer->moveNext());
        $this->assertNull($this->concreteLexer->lookahead);
    }

    public function testResetPositionEdgeCases(): void
    {
        // Empty input
        $this->concreteLexer->setInput('');
        foreach ([-1, 0, 10] as $offset) {
            $this->concreteLexer->resetPosition($offset);
            self::assertFalse($this->concreteLexer->moveNext());
            self::assertNull($this->concreteLexer->lookahead);
        }

        // Negative, mid-token, gap, and exact offsets
        $this->concreteLexer->setInput('price = 10');

        $this->concreteLexer->resetPosition(-5);
        self::assertTrue($this->concreteLexer->moveNext());
        self::assertEquals(new Token('price', 'string', 0), $this->concreteLexer->lookahead);

        // Mid-token offset (inside 'price' [0..4]) advances to '=' at offset 6
        $this->concreteLexer->resetPosition(2);
        self::assertTrue($this->concreteLexer->moveNext());
        self::assertEquals(new Token('=', 'operator', 6), $this->concreteLexer->lookahead);

        // Whitespace gap offset (5) advances to '=' at offset 6
        $this->concreteLexer->resetPosition(5);
        self::assertTrue($this->concreteLexer->moveNext());
        self::assertEquals(new Token('=', 'operator', 6), $this->concreteLexer->lookahead);

        // Exact last token offset (8)
        $this->concreteLexer->resetPosition(8);
        self::assertTrue($this->concreteLexer->moveNext());
        self::assertEquals(new Token(10, 'int', 8), $this->concreteLexer->lookahead);
        self::assertFalse($this->concreteLexer->moveNext());

        // Duplicate offsets from nested capturing groups return the first token at that offset
        $nestedLexer = new MutableLexer();
        $nestedLexer->addCatchablePattern('(foo)(bar)');
        $nestedLexer->setInput('foobar baz');

        $nestedLexer->resetPosition(0);
        self::assertTrue($nestedLexer->moveNext());
        self::assertEquals(new Token('foobar', 1, 0), $nestedLexer->lookahead);

        $nestedLexer->resetPosition(3);
        self::assertTrue($nestedLexer->moveNext());
        self::assertEquals(new Token('bar', 1, 3), $nestedLexer->lookahead);

        // Backward offsets from lookahead captures preserve first-match emission order
        $lookaheadLexer = new MutableLexer();
        $lookaheadLexer->addCatchablePattern('(?=.(.))');
        $lookaheadLexer->setInput('ab');

        $lookaheadLexer->resetPosition(1);
        self::assertTrue($lookaheadLexer->moveNext());
        self::assertEquals(new Token('b', 1, 1), $lookaheadLexer->lookahead);

        $lookaheadLexer->resetPosition(0);
        self::assertTrue($lookaheadLexer->moveNext());
        self::assertEquals(new Token('b', 1, 1), $lookaheadLexer->lookahead);

        $lookaheadLexer->resetPosition(2);
        self::assertFalse($lookaheadLexer->moveNext());

        // Backward offsets from repeated alternation captures preserve first-match emission order
        $alternationLexer = new MutableLexer();
        $alternationLexer->addCatchablePattern('(?:(a)|(b))+');
        $alternationLexer->setInput('ba x');

        $alternationLexer->resetPosition(1);
        self::assertTrue($alternationLexer->moveNext());
        self::assertEquals(new Token('a', 1, 1), $alternationLexer->lookahead);

        $alternationLexer->resetPosition(2);
        self::assertTrue($alternationLexer->moveNext());
        self::assertEquals(new Token('x', 1, 3), $alternationLexer->lookahead);

        // Reusing a lexer across two different unordered streams clears cached prefix maxima
        $lookaheadLexer->setInput('cd ef');
        $lookaheadLexer->resetPosition(4);
        self::assertTrue($lookaheadLexer->moveNext());
        self::assertEquals(new Token('f', 1, 4), $lookaheadLexer->lookahead);

        // Repeated parent::scan() calls detect backward offsets and invalidate any cached prefix maxima
        $multiScanFactory = static function (string ...$catchablePatterns) {
            return new /** @template-extends AbstractLexer<int, string> */ class ($catchablePatterns) extends AbstractLexer {
                /** @param string[] $catchablePatterns */
                public function __construct(private readonly array $catchablePatterns)
                {
                }

                public function scanAdditional(string $input): void
                {
                    $this->scan($input);
                }

                /** {@inheritDoc} */
                protected function getCatchablePatterns(): array
                {
                    return $this->catchablePatterns;
                }

                /** {@inheritDoc} */
                protected function getNonCatchablePatterns(): array
                {
                    return ['\s+'];
                }

                protected function getType(string &$value): int
                {
                    return 1;
                }
            };
        };

        $orderedMultiScan = $multiScanFactory('[a-z]+');
        $orderedMultiScan->setInput('a b');
        $orderedMultiScan->scanAdditional('c d');
        $orderedMultiScan->resetPosition(1);
        self::assertTrue($orderedMultiScan->moveNext());
        self::assertEquals(new Token('b', 1, 2), $orderedMultiScan->lookahead);

        $lookaheadMultiScan = $multiScanFactory('(?=.(.))');
        $lookaheadMultiScan->setInput('ab');
        $lookaheadMultiScan->resetPosition(1);
        self::assertTrue($lookaheadMultiScan->moveNext());
        self::assertEquals(new Token('b', 1, 1), $lookaheadMultiScan->lookahead);

        $lookaheadMultiScan->scanAdditional('xyza');
        $lookaheadMultiScan->resetPosition(2);
        self::assertTrue($lookaheadMultiScan->moveNext());
        self::assertEquals(new Token('z', 1, 2), $lookaheadMultiScan->lookahead);

        // Reusing a lexer across backward-offset, invalid UTF-8, empty, and ordered inputs resets cached state
        $alternationLexer->setInput("\xE9=10");
        $alternationLexer->resetPosition(0);
        self::assertTrue($alternationLexer->moveNext());
        self::assertEquals(new Token("\xE9=10", 1, 0), $alternationLexer->lookahead);
        $alternationLexer->resetPosition(1);
        self::assertFalse($alternationLexer->moveNext());

        $alternationLexer->setInput('');
        $alternationLexer->resetPosition(0);
        self::assertFalse($alternationLexer->moveNext());

        $alternationLexer->setInput('x y');
        $alternationLexer->resetPosition(2);
        self::assertTrue($alternationLexer->moveNext());
        self::assertEquals(new Token('y', 1, 2), $alternationLexer->lookahead);
    }

    public function testResetPositionDoesNotDegradeQuadratically(): void
    {
        $this->assertResetPositionSublinear($this->concreteLexer, str_repeat('a=', 8000), 16000);

        $unorderedLexer = new MutableLexer();
        $unorderedLexer->addCatchablePattern('(?:(a)|(b))+');
        $this->assertResetPositionSublinear($unorderedLexer, str_repeat('ba ', 4000), 12000);
    }

    /**
     * @param AbstractLexer<T, V> $lexer
     *
     * @template T of int|string
     * @template V of int|string
     */
    private function assertResetPositionSublinear(AbstractLexer $lexer, string $input, int $expectedTokens): void
    {
        $lexer->setInput($input);

        $firstOffsetToValue = [];
        $tokenCount         = 0;
        while ($lexer->moveNext()) {
            $token = $lexer->lookahead;
            if (! isset($firstOffsetToValue[$token->position])) {
                $firstOffsetToValue[$token->position] = $token->value;
            }

            $tokenCount++;
        }

        self::assertSame($expectedTokens, $tokenCount);

        $offsets = array_keys($firstOffsetToValue);
        sort($offsets);

        $cpuBefore  = function_exists('getrusage') ? getrusage() : false;
        $mismatches = 0;

        foreach ($offsets as $offset) {
            $lexer->resetPosition($offset);

            if (
                $lexer->moveNext()
                && $lexer->lookahead->position === $offset
                && $lexer->lookahead->value === $firstOffsetToValue[$offset]
            ) {
                continue;
            }

            $mismatches++;
        }

        $cpuAfter = function_exists('getrusage') ? getrusage() : false;

        self::assertSame(0, $mismatches);

        if ($cpuBefore === false || $cpuAfter === false) {
            return;
        }

        assert(
            is_int($cpuBefore['ru_utime.tv_sec'])
            && is_int($cpuBefore['ru_utime.tv_usec'])
            && is_int($cpuBefore['ru_stime.tv_sec'])
            && is_int($cpuBefore['ru_stime.tv_usec'])
            && is_int($cpuAfter['ru_utime.tv_sec'])
            && is_int($cpuAfter['ru_utime.tv_usec'])
            && is_int($cpuAfter['ru_stime.tv_sec'])
            && is_int($cpuAfter['ru_stime.tv_usec']),
        );

        $secDiff    = $cpuAfter['ru_utime.tv_sec'] - $cpuBefore['ru_utime.tv_sec']
            + $cpuAfter['ru_stime.tv_sec'] - $cpuBefore['ru_stime.tv_sec'];
        $usecDiff   = $cpuAfter['ru_utime.tv_usec'] - $cpuBefore['ru_utime.tv_usec']
            + $cpuAfter['ru_stime.tv_usec'] - $cpuBefore['ru_stime.tv_usec'];
        $cpuSeconds = $secDiff + $usecDiff / 1_000_000;

        self::assertLessThan(0.5, $cpuSeconds);
    }

    /** @phpstan-param list<Token<string, string|int>>  $expectedTokens */
    #[DataProvider('dataProvider')]
    public function testMoveNext(string $input, array $expectedTokens): void
    {
        $this->concreteLexer->setInput($input);
        $this->assertNull($this->concreteLexer->lookahead);

        for ($i = 0; $i < count($expectedTokens); $i++) {
            $this->assertTrue($this->concreteLexer->moveNext());
            $this->assertEquals($expectedTokens[$i], $this->concreteLexer->lookahead);
        }

        $this->assertFalse($this->concreteLexer->moveNext());
        $this->assertNull($this->concreteLexer->lookahead);
    }

    public function testSkipUntil(): void
    {
        $this->concreteLexer->setInput('price=10');

        $this->assertTrue($this->concreteLexer->moveNext());
        $this->concreteLexer->skipUntil('operator');

        $this->assertEquals(
            new Token('=', 'operator', 5),
            $this->concreteLexer->lookahead,
        );
    }

    public function testUtf8Mismatch(): void
    {
        $this->concreteLexer->setInput("\xE9=10");

        $this->assertTrue($this->concreteLexer->moveNext());

        $this->assertEquals(
            new Token("\xE9=10", 'string', 0),
            $this->concreteLexer->lookahead,
        );
    }

    /** @phpstan-param list<Token<string, string|int>> $expectedTokens */
    #[DataProvider('dataProvider')]
    public function testPeek(string $input, array $expectedTokens): void
    {
        $this->concreteLexer->setInput($input);
        foreach ($expectedTokens as $expectedToken) {
            $actualToken = $this->concreteLexer->peek();
            assert($actualToken !== null);
            $this->assertEquals($expectedToken, $actualToken);
            $this->assertSame($expectedToken->value, $actualToken->value);
            $this->assertSame($expectedToken->type, $actualToken->type);
            $this->assertSame($expectedToken->position, $actualToken->position);
        }

        $this->assertNull($this->concreteLexer->peek());
    }

    /** @phpstan-param list<Token<string, string|int>> $expectedTokens */
    #[DataProvider('dataProvider')]
    public function testGlimpse(string $input, array $expectedTokens): void
    {
        $this->concreteLexer->setInput($input);

        foreach ($expectedTokens as $expectedToken) {
            $actualToken = $this->concreteLexer->glimpse();
            assert($actualToken !== null);
            $this->assertEquals($expectedToken, $actualToken);
            $this->assertEquals($expectedToken, $this->concreteLexer->glimpse());
            $this->assertSame($expectedToken->value, $actualToken->value);
            $this->assertSame($expectedToken->type, $actualToken->type);
            $this->assertSame($expectedToken->position, $actualToken->position);
            $this->concreteLexer->moveNext();
        }

        $this->assertNull($this->concreteLexer->peek());
    }

    /** @phpstan-return list<array{string, int, string}> */
    public static function inputUntilPositionDataProvider(): array
    {
        return [
            ['price=10', 5, 'price'],
        ];
    }

    #[DataProvider('inputUntilPositionDataProvider')]
    public function testGetInputUntilPosition(
        string $input,
        int $position,
        string $expectedInput,
    ): void {
        $this->concreteLexer->setInput($input);

        $this->assertSame($expectedInput, $this->concreteLexer->getInputUntilPosition($position));
    }

    /** @phpstan-param list<Token<string, string|int>> $expectedTokens */
    #[DataProvider('dataProvider')]
    public function testIsNextToken(string $input, array $expectedTokens): void
    {
        $this->concreteLexer->setInput($input);

        $this->concreteLexer->moveNext();
        for ($i = 0; $i < count($expectedTokens); $i++) {
            assert($expectedTokens[$i]->type !== null);
            $this->assertTrue($this->concreteLexer->isNextToken($expectedTokens[$i]->type));
            $this->concreteLexer->moveNext();
        }
    }

    /** @phpstan-param list<Token<string, string|int>> $expectedTokens */
    #[DataProvider('dataProvider')]
    public function testIsNextTokenAny(string $input, array $expectedTokens): void
    {
        $allTokenTypes = array_map(static function ($token): string {
            assert($token->type !== null);

            return $token->type;
        }, $expectedTokens);

        $this->concreteLexer->setInput($input);

        $this->concreteLexer->moveNext();
        for ($i = 0; $i < count($expectedTokens); $i++) {
            assert($expectedTokens[$i]->type !== null);
            $this->assertTrue($this->concreteLexer->isNextTokenAny([$expectedTokens[$i]->type]));
            $this->assertTrue($this->concreteLexer->isNextTokenAny($allTokenTypes));
            $this->concreteLexer->moveNext();
        }
    }

    public function testGetLiteral(): void
    {
        $this->assertSame('Doctrine\Tests\Common\Lexer\ConcreteLexer::INT', $this->concreteLexer->getLiteral('int'));
        $this->assertSame('fake_token', $this->concreteLexer->getLiteral('fake_token'));
    }

    public function testGetLiteralWithEnumLexer(): void
    {
        $enumLexer = new EnumLexer();
        $this->assertSame(
            'Doctrine\Tests\Common\Lexer\TokenType::OPERATOR',
            $enumLexer->getLiteral(TokenType::OPERATOR),
        );
    }

    public function testIsA(): void
    {
        $this->assertTrue($this->concreteLexer->isA('11', 'int'));
        $this->assertTrue($this->concreteLexer->isA('1.1', 'int'));
        $this->assertTrue($this->concreteLexer->isA('=', 'operator'));
        $this->assertTrue($this->concreteLexer->isA('>', 'operator'));
        $this->assertTrue($this->concreteLexer->isA('<', 'operator'));
        $this->assertTrue($this->concreteLexer->isA('fake_text', 'string'));
    }

    public function testAddCatchablePatternsToMutableLexer(): void
    {
        $mutableLexer = new MutableLexer();
        $mutableLexer->addCatchablePattern('[a-z]');
        $mutableLexer->setInput('one');
        $token = $mutableLexer->glimpse();

        $this->assertNotNull($token);
        $this->assertEquals('o', $token->value);

        $mutableLexer = new MutableLexer();
        $mutableLexer->addCatchablePattern('[a-z]+');
        $mutableLexer->setInput('one');
        $token = $mutableLexer->glimpse();

        $this->assertNotNull($token);
        $this->assertEquals('one', $token->value);
    }

    public function testMarkerAnnotationLocaleTr(): void
    {
        setlocale(LC_ALL, 'tr_TR.utf8', 'tr_TR');
        $mutableLexer = new MutableLexer();
        $mutableLexer->addCatchablePattern('[a-z_\\\][a-z0-9_\:\\\]*[a-z_][a-z0-9_]*');
        $mutableLexer->addCatchablePattern('(?:[+-]?[0-9]+(?:[\.][0-9]+)*)(?:[eE][+-]?[0-9]+)?');
        $mutableLexer->addCatchablePattern('"(?:""|[^"])*+"');
        $mutableLexer->setInput('@ODM\Id');

        self::assertNull($mutableLexer->token);
        self::assertNull($mutableLexer->lookahead);
        self::assertTrue($mutableLexer->moveNext());
        self::assertNull($mutableLexer->token);
        self::assertNotNull($mutableLexer->lookahead);
        self::assertEquals('@', $mutableLexer->lookahead->value);
        self::assertTrue($mutableLexer->moveNext());
        self::assertNotNull($mutableLexer->token);
        self::assertEquals('@', $mutableLexer->token->value);
        self::assertEquals('ODM\Id', $mutableLexer->lookahead->value);
    }

    public function testCanTokenizeFloatValue(): void
    {
        $lexer = new /** @template-extends AbstractLexer<int, string|int|float|bool> */ class () extends AbstractLexer {
            final public const T_NONE    = 1;
            final public const T_INTEGER = 2;
            final public const T_FLOAT   = 4;
            final public const T_BOOL    = 8;

            protected function getType(string|int|float|bool &$value): int
            {
                if ($value === 'y') {
                    $value = true;

                    return self::T_BOOL;
                }

                if (is_numeric($value)) {
                    $value += 0;

                    if (is_int($value)) {
                        return self::T_INTEGER;
                    }

                    return self::T_FLOAT;
                }

                return self::T_NONE;
            }

            /** {@inheritDoc} */
            protected function getCatchablePatterns(): array
            {
                return [
                    '(?:[0-9]+)(?:[\.][0-9]+)?(?:e[+-]?[0-9]+)?',
                    'y',
                ];
            }

            /** {@inheritDoc} */
            protected function getNonCatchablePatterns(): array
            {
                return ['\s+'];
            }
        };

        $lexer->setInput('123.456');
        $token = $lexer->peek();
        assert($token !== null);
        self::assertSame(123.456, $token->value, 'expect a real float, not a numerical string');

        $lexer->setInput('y');
        $token = $lexer->peek();
        assert($token !== null);
        self::assertTrue($token->value, 'expect a real bool, not a numerical string');
    }
}
