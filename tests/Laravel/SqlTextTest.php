<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Support\SqlText;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * The SQL text of a breadcrumb carries no literal values: string and numeric literals become "?".
 */
class SqlTextTest extends PHPUnitTestCase
{
    public function testStringAndNumericLiteralsAreReplaced(): void
    {
        $this->assertSame(
            'SELECT "users".* FROM "users" WHERE email = ? AND age > ? AND "users"."id" = $1 LIMIT ?',
            SqlText::maskLiterals(
                'SELECT "users".* FROM "users" WHERE email = \'jane@mail.example.test\' AND age > 41 AND "users"."id" = $1 LIMIT 10'
            )
        );
    }

    public function testIdentifiersKeywordsAndPlaceholdersAreKept(): void
    {
        $kept = [
            'SELECT `users`.`id`, t1.col_2 FROM `users` AS t1 WHERE a = ? AND b = :name AND c = $12',
            'INSERT INTO "orders" ("user_id", "total") VALUES ($1, $2) RETURNING "id"',
            "UPDATE users2 SET x = y\nWHERE z IS NULL",
            'select * from "jobs" where "queue" = ? and (("reserved_at" is null and "available_at" <= ?)) limit ?',
            'SELECT "größe" FROM "straße" WHERE id = ?',
        ];
        foreach ($kept as $sql) {
            $this->assertSame($sql, SqlText::maskLiterals($sql));
        }
    }

    public function testEveryFormOfALiteralIsReplaced(): void
    {
        $this->assertSame('a = ? AND b = ? AND c = ?', SqlText::maskLiterals("a = 'it''s' AND b = '' AND c = 'x'"));
        $this->assertSame('a IN (?, ?, -?, ?, ?) OFFSET ?', SqlText::maskLiterals('a IN (1, 2.5, -3, 1e10, 0xFF) OFFSET 20'));
        $this->assertSame('a = ? AND d = ?::date', SqlText::maskLiterals("a = 'multi\nline' AND d = '2026-01-01'::date"));
        $this->assertSame(
            'a = ? AND b = ? AND c = $1',
            SqlText::maskLiterals('a = $$dollar \'quoted\'$$ AND b = $tag$x $$ y$tag$ AND c = $1')
        );
        $this->assertSame('a = E? AND b = N?', SqlText::maskLiterals("a = E'x' AND b = N'y'"));
        $this->assertSame(
            'name = ? AND mail = ?',
            SqlText::maskLiterals('name = "Jane Doe" AND mail = "jane@mail.example.test"')
        );
        $this->assertSame('name = ? AND note = ?', SqlText::maskLiterals("name = 'Zoë Müller' AND note = 'naïve'"));
    }

    public function testALiteralThatDoesNotEndIsReplaced(): void
    {
        $this->assertSame('a = ? AND b = ?', SqlText::maskLiterals("a = 1 AND b = 'cut in the mid"));
        $this->assertSame('a = ?', SqlText::maskLiterals('a = $$never closed'));
        $this->assertSame('a = ? AND b = ?', SqlText::maskLiterals("a = 'x' AND b = 'ends with a backslash\\"));
        $this->assertSame('a = ?', SqlText::maskLiterals('a = "never closed'));
    }

    /**
     * MySQL reads \' as a quote inside the string, PostgreSQL and SQLite end the string there. The two
     * readings end in different places, so nothing after such a literal is sent.
     */
    public function testNothingIsSentAfterALiteralWithABackslashBeforeAQuote(): void
    {
        $this->assertSame('name = ?', SqlText::maskLiterals("name = 'O\\'Brien' AND note = 'secretnote' AND id = 5"));
        $this->assertSame('path = ?', SqlText::maskLiterals("path = 'C:\\' AND note = 'secretnote' AND id = 5"));
        $this->assertSame('a = ? AND b = ?', SqlText::maskLiterals("a = 'back\\\\slash' AND b = 2"));
    }

    public function testTextThatCannotBeReadIsNotSent(): void
    {
        $this->assertSame('[Filtered]', SqlText::maskLiterals("a = '\xFF\xFE' AND b = 1"));
        $this->assertSame('', SqlText::maskLiterals(''));
    }

    public function testLiteralsAreFoundInLinearTime(): void
    {
        $hostile = [
            str_repeat("'", 100000), str_repeat("''", 50000), str_repeat("'a", 50000), str_repeat("\\'", 50000),
            str_repeat("'\\", 50000), "'" . str_repeat('\\', 100000), str_repeat('"', 100000), str_repeat('"a', 50000),
            str_repeat('$', 100000), str_repeat('$a$', 34000), str_repeat('$$a', 34000), str_repeat('1', 100000),
            str_repeat('1.', 50000), str_repeat('1e', 50000), "'" . str_repeat('a', 100000), str_repeat('`', 100000),
            str_repeat("a'b\"c", 20000), str_repeat("-- it's\n", 12500), str_repeat('$a', 50000), str_repeat('a$', 50000),
        ];

        $started = microtime(true);
        foreach ($hostile as $text) {
            $this->assertGreaterThanOrEqual(100000, strlen($text));
            $masked = SqlText::maskLiterals($text);
            $this->assertLessThanOrEqual(strlen($text), strlen($masked));
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
        $this->assertSame('?', SqlText::maskLiterals(str_repeat("''", 50000)));
        $this->assertSame('?', SqlText::maskLiterals("'" . str_repeat('a', 100000)));
    }
}
