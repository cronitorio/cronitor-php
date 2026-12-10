<?php

namespace Cronitor\Tests;

use AspectMock\Test as test;

final class MonitorTest extends TestBase
{
    private $monitor;
    private $key = 'monitor1234';
    private $apiKey = 'api1234';
    private $apiVersion = '2020-01-01';
    private $env = 'test';

    protected function setUp(): void
    {
        $this->monitor = new \Cronitor\Monitor($this->key, $this->apiKey, $this->apiVersion, $this->env);
    }

    public function testIsInitializable()
    {
        $this->assertEquals($this->key, $this->monitor->key);
        $this->assertEquals($this->apiKey, $this->monitor->apiKey);
        $this->assertEquals($this->apiVersion, $this->monitor->apiVersion);
        $this->assertEquals($this->env, $this->monitor->env);
    }

    public function testPut()
    {
        $params = [
            'monitors' => [],
            'rollback' => true
        ];
        $mockResponse = [
            'code' => 200,
            'content' => "{\"monitors\": [{\"key\": \"$this->key\"}]}"
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['put' => $mockResponse]);

        $result = \Cronitor\Monitor::put($this->apiKey, $this->apiVersion, $params);
        $this->assertInstanceOf(\Cronitor\Monitor::class, $result);
        $this->assertEquals($this->key, $result->key);
    }

    public function testDelete()
    {
        $mockResponse = [
            'code' => 204,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['delete' => $mockResponse]);

        $result = \Cronitor\Monitor::delete($this->apiKey, $this->apiVersion, $this->key);
        $this->assertEquals($mockResponse, $result);
    }

    public function testGetYaml()
    {
        $content = "yaml";
        $mockResponse = [
            'code' => 200,
            'content' => $content
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = \Cronitor\Monitor::getYaml($this->apiKey, $this->apiVersion);
        $this->assertEquals($content, $result);
    }

    public function testGetYamlFailure()
    {
        $content = "yaml";
        $mockResponse = [
            'code' => 500,
            'content' => $content
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);
        $this->expectException(\Exception::class);
        $result = \Cronitor\Monitor::getYaml($this->apiKey, $this->apiVersion);
    }

    public function testPing()
    {
        $mockResponse = [
            'code' => 200,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = $this->monitor->ping([]);
        $this->assertTrue($result);
    }

    public function testPingEncodesQueryValues()
    {
        $paths = new \ArrayObject();
        test::double('Cronitor\HttpClient', [
            'get' => function ($path) use ($paths) {
                $paths->append($path);
                return ['code' => 200, 'content' => ''];
            },
        ]);

        $this->monitor->ping([
            'state' => 'fail',
            'message' => 'Division by zero: a&b=1 #50% "x"',
            'metrics' => ['count' => 3],
        ]);

        $this->assertStringNotContainsString(' ', $paths[0]);
        parse_str(ltrim($paths[0], '?'), $query);
        $this->assertSame('fail', $query['state']);
        $this->assertSame('Division by zero: a&b=1 #50% "x"', $query['message']);
        $this->assertSame('count:3', $query['metric']);
    }

    public function testPause()
    {
        $mockResponse = [
            'code' => 200,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = $this->monitor->pause();
        $this->assertTrue($result);
    }

    public function testUnpause()
    {
        $mockResponse = [
            'code' => 200,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = $this->monitor->unpause();
        $this->assertTrue($result);
    }

    public function testGetData()
    {
        $mockResponse = [
            'code' => 200,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = $this->monitor->getData();
        $this->assertEquals('', $result);
    }

    public function testSetData()
    {
        $data = ["monitors" => []];

        $result = $this->monitor->setData($data);
        $this->assertTrue($result);
        $this->assertEquals($data, $this->monitor->getData());
    }

    public function testMonitorDataIsADeclaredProperty()
    {
        // A dynamic property is deprecated since PHP 8.2: under an errors-to-exceptions handler put(),
        // setData() and getData() threw into the application.
        test::double('Cronitor\HttpClient', ['put' => [
            'code' => 200,
            'content' => "{\"monitors\": [{\"key\": \"$this->key\", \"name\": \"Nightly\"}]}",
        ]]);
        $previousReporting = error_reporting(E_ALL);
        set_error_handler(function ($severity, $message, $file, $line) {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $monitor = \Cronitor\Monitor::put($this->apiKey, $this->apiVersion, ['key' => $this->key]);
            $this->assertTrue($this->monitor->setData(['name' => 'Hourly']));
        } finally {
            restore_error_handler();
            error_reporting($previousReporting);
        }

        $this->assertSame('Nightly', $monitor->data['name']);
        $this->assertSame('Nightly', $monitor->getData()['name']);
        $this->assertSame(['name' => 'Hourly'], $this->monitor->getData());
        $this->assertTrue((new \ReflectionProperty(\Cronitor\Monitor::class, 'data'))->isPublic());
    }

    public function testAFailedPingIsRetriedOnASingleHostOnlyAndBacksOffForWholeSeconds()
    {
        // sleep() takes an int: a float with a fractional part is a deprecation on PHP 8.1+, which an
        // errors-to-exceptions handler turned into an exception thrown out of ping().
        $slept = [];
        test::func('Cronitor', 'sleep', function ($seconds) use (&$slept) {
            $slept[] = $seconds;
            return 0;
        });
        $requests = 0;
        test::double('Cronitor\HttpClient', ['get' => function () use (&$requests) {
            $requests += 1;
            throw new \Exception('connection refused');
        }]);

        // The default hosts get one request each.
        $this->assertFalse($this->monitor->ping(['state' => 'run']));
        $this->assertSame(3, $requests);
        $this->assertSame([], $slept);

        $client = new \Cronitor\Client($this->apiKey, ['ingestUrl' => 'http://127.0.0.1:9']);
        $client->monitor($this->key)->ping(['state' => 'run']);

        $this->assertCount(\Cronitor\Monitor::PING_RETRY_THRESHOLD, $slept);
        foreach ($slept as $seconds) {
            $this->assertIsInt($seconds);
        }
    }

    public function testOk()
    {
        $mockResponse = [
            'code' => 200,
            'content' => ""
        ];
        $mockHttpClient = test::double('Cronitor\HttpClient', ['get' => $mockResponse]);

        $result = $this->monitor->ok();
        $this->assertTrue($result);
    }

    public function testCleanMetrics()
    {
        $metrics = [
            'key1' => 'value1',
            'key2' => 'value2',
            'key3' => 'value3'
        ];

        $method = new \ReflectionMethod('\Cronitor\Monitor', 'cleanMetrics');

        $cleanMetricsResult = $method->invokeArgs($this->monitor, [$metrics]);

        $this->assertSame('key1:value1', $cleanMetricsResult[0]);
        $this->assertArrayNotHasKey('key1', $cleanMetricsResult);
    }
}
