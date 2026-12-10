<?php

namespace Cronitor\Tests;

use Cronitor\RequestData;

/**
 * A request header can hold a URL: the userinfo and the secret query values of that URL must not be sent.
 * The check reads the value of the header, not a list of header names.
 */
final class UrlHeaderTest extends TestBase
{
    private function headers(array $headers)
    {
        // sendDefaultPii is on, so that only the secret values are replaced
        $request = RequestData::build('GET', 'https://shop.example.com/cart', '', $headers, ['sendDefaultPii' => true]);

        return $request['headers'];
    }

    public function urlHeaders()
    {
        return [
            'absolute URL in any header' => [
                'X-Callback-Url',
                'https://hooks.example.com/cb?token=HEADER-SECRET&page=2',
                'https://hooks.example.com/cb?token=[Filtered]&page=2',
            ],
            'userinfo' => [
                'X-Upstream',
                'https://deploy:HEADER-SECRET@git.example.com/repo.git',
                'https://git.example.com/repo.git',
            ],
            'userinfo in Origin' => [
                'Origin',
                'https://user:HEADER-SECRET@shop.example.com',
                'https://shop.example.com',
            ],
            'path with a query' => [
                'X-Original-Url',
                '/reset?token=HEADER-SECRET&step=2',
                '/reset?token=[Filtered]&step=2',
            ],
            'rewrite header' => [
                'X-Rewrite-Url',
                '/oauth/callback?code=HEADER-SECRET&state=abc',
                '/oauth/callback?code=[Filtered]&state=abc',
            ],
            'forwarded URI' => [
                'X-Forwarded-Uri',
                '/cb?access_token=HEADER-SECRET',
                '/cb?access_token=[Filtered]',
            ],
            'fragment' => [
                'X-Return-To',
                'https://app.example.com/done#HEADER-SECRET',
                'https://app.example.com/done',
            ],
            'URL after other text' => [
                'Link',
                '<https://u:HEADER-SECRET@cdn.example.com/a.css>; rel=preload',
                '<https://cdn.example.com/a.css>; rel=preload',
            ],
            'referer with userinfo' => [
                'Referer',
                'https://user:HEADER-SECRET@shop.example.com/login?next=%2Fcart',
                'https://shop.example.com/login?next=%2Fcart',
            ],
            'referer with a fragment' => [
                'Referer',
                'https://shop.example.com/app#/reset/HEADER-SECRET',
                'https://shop.example.com/app',
            ],
        ];
    }

    /**
     * @dataProvider urlHeaders
     */
    public function testUrlInAHeaderIsFiltered($name, $value, $expected)
    {
        $headers = $this->headers([$name => $value]);

        $this->assertSame($expected, $headers[strtolower($name)]);
        $this->assertStringNotContainsString('HEADER-SECRET', json_encode($headers));
    }

    public function testFromGlobalsFiltersTheSameHeaders()
    {
        $request = RequestData::fromGlobals([
            'REQUEST_METHOD' => 'GET',
            'HTTP_HOST' => 'shop.example.com',
            'REQUEST_URI' => '/cart',
            'HTTP_X_ORIGINAL_URL' => '/reset?token=HEADER-SECRET',
            'HTTP_X_CALLBACK' => 'https://u:HEADER-SECRET@hooks.example.com/cb?api_key=HEADER-SECRET',
        ], true);

        $this->assertSame('/reset?token=[Filtered]', $request['headers']['x-original-url']);
        $this->assertSame('https://hooks.example.com/cb?api_key=[Filtered]', $request['headers']['x-callback']);
    }

    public function testOtherHeadersAreNotChanged()
    {
        $headers = $this->headers([
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Test/1.0',
            'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            'X-Question' => 'is a=b?',
            'Host' => 'shop.example.com:8443',
        ]);

        $this->assertSame('Mozilla/5.0 (X11; Linux x86_64) Test/1.0', $headers['user-agent']);
        $this->assertSame('text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', $headers['accept']);
        $this->assertSame('is a=b?', $headers['x-question']);
        $this->assertSame('shop.example.com:8443', $headers['host']);
    }

    public function testUserinfoIsRemovedFromTheUrlOfTheRequest()
    {
        $request = RequestData::build('GET', 'https://user:HEADER-SECRET@shop.example.com/cart?page=2', '', []);

        $this->assertSame('https://shop.example.com/cart', $request['url']);
    }

    public function testALongHostileHeaderIsFilteredInLinearTime()
    {
        $inputs = [
            str_repeat('://a', 30000),
            '://' . str_repeat('a', 110000),
            'https://h/?' . str_repeat('a=b&', 30000),
            str_repeat('?', 110000) . '://',
            '/' . str_repeat('?#', 55000),
        ];
        $started = microtime(true);
        foreach ($inputs as $input) {
            $this->assertGreaterThanOrEqual(100000, strlen($input));
            $this->headers(['X-Callback-Url' => $input]);
        }
        $this->assertLessThan(5.0, microtime(true) - $started);
    }
}
