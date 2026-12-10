<?php

namespace Cronitor\Tests;

use Cronitor\RequestData;

/**
 * Without sendDefaultPii the value of every query parameter is replaced; the names stay.
 */
final class QueryValuesTest extends TestBase
{
    const QUERY = 'email=jane%40example.test&phone=%2B15550100&page=2&token=tokvalue1&flag&empty=&tags[]=a&tags[]=b';

    private function server(array $more = [])
    {
        return $more + [
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'shop.example.com',
            'REQUEST_URI' => '/search?' . self::QUERY,
        ];
    }

    public function testEveryQueryValueIsReplacedWithoutSendDefaultPii()
    {
        $request = RequestData::fromGlobals($this->server(), false);

        $this->assertSame(
            'email=[Filtered]&phone=[Filtered]&page=[Filtered]&token=[Filtered]&flag&empty=&tags[]=[Filtered]&tags[]=[Filtered]',
            $request['query_string']
        );
        $this->assertSame('http://shop.example.com/search', $request['url']);
        $encoded = json_encode($request);
        $this->assertStringNotContainsString('jane', $encoded);
        $this->assertStringNotContainsString('15550100', $encoded);
    }

    public function testOnlySensitiveValuesAreReplacedWithSendDefaultPii()
    {
        $request = RequestData::fromGlobals($this->server(), true);

        $this->assertSame(
            'email=jane%40example.test&phone=%2B15550100&page=2&token=[Filtered]&flag&empty=&tags[]=a&tags[]=b',
            $request['query_string']
        );
    }

    public function testBuildWithoutTheOptionReplacesEveryValue()
    {
        $request = RequestData::build('GET', 'https://shop.example.com/search?q=jane+doe&page=2', '', []);

        $this->assertSame('https://shop.example.com/search', $request['url']);
        $this->assertSame('q=[Filtered]&page=[Filtered]', $request['query_string']);
    }

    public function testAUrlInAHeaderLosesItsQueryValuesWithoutSendDefaultPii()
    {
        $server = $this->server([
            'HTTP_REFERER' => 'https://shop.example.com/search?q=jane+doe&page=2&utm_source',
            'HTTP_X_ORIGINAL_URL' => '/account?email=jane%40example.test',
        ]);

        $off = RequestData::fromGlobals($server, false);
        $on = RequestData::fromGlobals($server, true);

        $this->assertSame('https://shop.example.com/search?q=[Filtered]&page=[Filtered]&utm_source', $off['headers']['referer']);
        $this->assertSame('/account?email=[Filtered]', $off['headers']['x-original-url']);
        $this->assertSame('https://shop.example.com/search?q=jane+doe&page=2&utm_source', $on['headers']['referer']);
        $this->assertSame('/account?email=jane%40example.test', $on['headers']['x-original-url']);
    }

    public function testTheHelpersReplaceEveryValueUnlessToldOtherwise()
    {
        $this->assertSame('a=[Filtered]&flag', RequestData::filterQueryString('a=1&flag'));
        $this->assertSame('a=1&token=[Filtered]&flag', RequestData::filterQueryString('?a=1&token=t&flag', true));
        $this->assertSame('token=[Filtered]', RequestData::filterQueryString('token'));
        $this->assertSame('/x?a=[Filtered]', RequestData::filterUrl('/x?a=1#frag'));
        $this->assertSame('/x?a=1', RequestData::filterUrl('/x?a=1#frag', true));
    }

    public function testALongQueryIsFilteredInLinearTime()
    {
        $inputs = [
            str_repeat('a=b&', 30000),
            str_repeat('&', 110000),
            str_repeat('=', 110000),
            str_repeat('a%5B%5D=1&', 12000),
        ];
        $started = microtime(true);
        foreach ($inputs as $input) {
            $this->assertGreaterThanOrEqual(100000, strlen($input));
            RequestData::filterQueryString($input, false);
            RequestData::filterQueryString($input, true);
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
    }
}
