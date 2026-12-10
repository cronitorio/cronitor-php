<?php

namespace Cronitor\Tests;

use Cronitor\TextScrubber;
use PHPUnit\Framework\TestCase;

/**
 * The scrubber for free text: what it replaces, what it keeps, and how long it takes.
 */
final class TextScrubberTest extends TestCase
{
    /**
     * @dataProvider secretTexts
     */
    public function testSecretsAreReplaced($text, $expected)
    {
        $this->assertSame($expected, TextScrubber::secrets($text));
    }

    public function secretTexts()
    {
        return [
            'URL user and password' => [
                'connect to postgres://app:dbpass55@db.internal:5432/prod failed',
                'connect to postgres://[Filtered]@db.internal:5432/prod failed',
            ],
            'URL user only' => ['GET https://deploy-key@git.example.test/x', 'GET https://[Filtered]@git.example.test/x'],
            'Bearer value' => ['got 401 for Bearer abcdef0123456789', 'got 401 for Bearer [Filtered]'],
            'Basic value' => ['header Basic dXNlcjpwYXNzd29yZA== sent', 'header Basic [Filtered] sent'],
            'header line' => ['Authorization: Bearer abc.def-123', 'Authorization: [Filtered]'],
            'name=value' => ['login failed password=hunter2 for user=jane', 'login failed password=[Filtered] for user=jane'],
            'name: value' => ['api_key: sk_live_abc123, region: eu', 'api_key: [Filtered], region: eu'],
            'part of a name' => ['DB_PASSWORD=s3cr3t X-Api-Key: k1 userPin=1234', 'DB_PASSWORD=[Filtered] X-Api-Key: [Filtered] userPin=[Filtered]'],
            'query of a URL' => [
                'GET https://shop.example.test/cb?page=2&token=tok_abc123&code=oauth99#top',
                'GET https://shop.example.test/cb?page=2&token=[Filtered]&code=[Filtered]',
            ],
            'JSON' => ['{"user":"jane","password":"p\"q r","n":1}', '{"user":"jane","password":"[Filtered]","n":1}'],
            'PHP array' => ["['secret' => 'a b c', 'id' => 7]", "['secret' => '[Filtered]', 'id' => 7]"],
            'print_r' => ["[token] => abc123\n[id] => 7", "[token] => [Filtered]\n[id] => 7"],
            'quote that does not end' => ['password="hunter2 and more', 'password="[Filtered]'],
            'card number' => ['paid with 4111 1111 1111 1111 today', 'paid with [Filtered] today'],
            'card number with dashes' => ['card 5500-0000-0000-0004.', 'card [Filtered].'],
        ];
    }

    /**
     * @dataProvider keptTexts
     */
    public function testOtherTextIsKept($text)
    {
        $this->assertSame($text, TextScrubber::secrets($text));
    }

    public function keptTexts()
    {
        return [
            ['Call to undefined method App\\Models\\User::charge() in /srv/app/User.php:42'],
            ['mail to jane@mail.example.test from 203.0.113.9 failed'],
            ['Basic authentication is off, Bearer authentication is on'],
            ['Unknown key: colour, author: jane, keyboard=us, status_code=500, zip_code=10115'],
            ['SQLSTATE[23000]: Duplicate entry \'7\' for key \'users.PRIMARY\''],
            ['order 1234567890123456 has 12 items, phone 0049 30 1234 5678 90'],
            ['GET https://shop.example.test/orders?page=2&sort=asc at 12:34:56'],
            ['code: E42, pinned=1, passenger=2, tokenizer.php'],
        ];
    }

    public function testSecretsHandlesOtherValues()
    {
        $this->assertSame('', TextScrubber::secrets(''));
        $this->assertNull(TextScrubber::secrets(null));
        $this->assertSame(42, TextScrubber::secrets(42));
        $this->assertSame("bad \xFF byte password=[Filtered]", TextScrubber::secrets("bad \xFF byte password=hunter2"));
        $this->assertSame('password=[Filtered]', TextScrubber::secrets('password=[Filtered]'));
    }

    /**
     * @dataProvider addressTexts
     */
    public function testAddressesAreReplaced($text, $expected)
    {
        $this->assertSame($expected, TextScrubber::addresses($text));
    }

    public function addressTexts()
    {
        return [
            ['Welcome mail sent to jane.doe+shop@mail.example.test from 203.0.113.9', 'Welcome mail sent to [Filtered] from [Filtered]'],
            ['a <jane@mail.example.test>, b mailto:joe_1@x.example.co.uk.', 'a <[Filtered]>, b mailto:[Filtered].'],
            ['ip=10.0.0.1, host 120.0.0.0. next 192.168.1.20:8080', 'ip=[Filtered], host [Filtered]. next [Filtered]:8080'],
            ['2001:0db8:85a3:0000:0000:8a2e:0370:7334 up', '[Filtered] up'],
            ['Blocked 2001:db8::8a2e:370:7334 and fe80::1, peer [::1]:3000', 'Blocked [Filtered] and [Filtered], peer [[Filtered]]:3000'],
            ['from ::1 and (::1) and fe80::1%eth0', 'from [Filtered] and ([Filtered]) and [Filtered]%eth0'],
            ['peer dead:beef::cafe', 'peer [Filtered]'],
        ];
    }

    /**
     * @dataProvider notAddresses
     */
    public function testTextThatOnlyLooksLikeAnAddressIsKept($text)
    {
        $this->assertSame($text, TextScrubber::addresses($text));
    }

    public function notAddresses()
    {
        return [
            ['at 12:34:56 the job App\\Jobs\\Charge ran'],
            ['Foo::bar() and Dead::Beef and Dead::Beef::Cafe and parent::__construct()'],
            ['version 1.2.3 of v1.2.3.4, section 1.2.3.4.5'],
            ['user@ and @host and user@host alone'],
            ['x::1x and a1::Bar and 12:34:56:78 and aa:bb:cc:dd:ee:ff'],
            ['SQLSTATE[HY000] [2002] Connection refused'],
        ];
    }

    public function testLogTextMasksAddressesOnlyWithoutPii()
    {
        $line = 'GET https://jane:s3cretpw@db.example.test/x password=hunter2 for joe@mail.example.test from 10.0.0.1';

        $this->assertSame(
            'GET https://[Filtered]@db.example.test/x password=[Filtered] for [Filtered] from [Filtered]',
            TextScrubber::logText($line, false)
        );
        $this->assertSame(
            'GET https://[Filtered]@db.example.test/x password=[Filtered] for joe@mail.example.test from 10.0.0.1',
            TextScrubber::logText($line, true)
        );
        $this->assertSame('::ffff:[Filtered]', TextScrubber::addresses('::ffff:10.0.0.1'));
    }

    public function testEveryPatternReadsAHostileTextInLinearTime()
    {
        $hostile = [
            str_repeat('a', 100000), str_repeat('a.', 50000), str_repeat('a@', 50000), 'a@' . str_repeat('b', 100000),
            'a@' . str_repeat('b.', 50000), str_repeat('@', 100000), str_repeat('1.', 50000), str_repeat('1.2.3.', 17000),
            str_repeat('1', 100000), str_repeat('1 ', 50000), str_repeat(':', 100000), str_repeat('a:', 50000),
            str_repeat('1::', 34000), '::' . str_repeat('a:', 50000), str_repeat('ab:cd::', 15000),
            str_repeat('://', 34000), str_repeat('https://', 12500), 'x://' . str_repeat('a', 100000),
            str_repeat('://a', 25000), str_repeat('Bearer ', 15000), 'Bearer' . str_repeat(' ', 100000),
            str_repeat('a=', 50000), str_repeat('password=', 12000), str_repeat('password="', 10000),
            'password="' . str_repeat('\\"', 50000), "password='" . str_repeat("\\", 100000), str_repeat('pw: ', 25000),
            str_repeat('a', 70) . str_repeat('=a', 50000), str_repeat('k=>', 34000), str_repeat('token=x&', 12500),
            str_repeat('?', 100000), str_repeat('[', 100000), str_repeat('4111 ', 20000), str_repeat('-', 100000),
        ];

        $started = microtime(true);
        foreach ($hostile as $text) {
            $this->assertGreaterThanOrEqual(100000, strlen($text));
            $this->assertIsString(TextScrubber::secrets($text));
            $this->assertIsString(TextScrubber::addresses($text));
        }
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(5.0, $elapsed, 'all hostile texts together');
    }

    public function testAPatternThatFailsGivesThePlaceholder()
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $text = 'password="' . str_repeat('\\"', 2000) . ' and jane@mail.example.test ' . str_repeat('a.', 2000);
            $this->assertSame('[Filtered]', TextScrubber::secrets($text));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }
}
