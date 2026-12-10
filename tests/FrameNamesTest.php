<?php

namespace Cronitor\Tests;

use Cronitor\Capture;
use Cronitor\Client;
use Cronitor\Transport;

/**
 * The server groups events by (file, function) of the in-app frames. A function name must therefore
 * not change with the PHP version, the deploy path, or the line a closure happens to start on.
 */
final class FrameNamesTest extends TestBase
{
    private function recorderClient(\ArrayObject $recorded)
    {
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);
        $client->setTransport(new Transport(function ($url, $body) use ($recorded) {
            $recorded->append(json_decode(explode("\n", gzdecode($body))[2], true));
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        return $client;
    }

    public function namesAsPhpReportsThem()
    {
        return [
            'closure in a file, PHP 8.4' => ['{closure:/srv/releases/41/app/handler.php:5}', '{closure}'],
            'closure in a file, PHP 8.3' => ['{closure}', '{closure}'],
            'closure in a namespaced file, PHP 8.3' => ['App\\{closure}', '{closure}'],
            'closure in a function, PHP 8.4' => ['{closure:App\\handle():12}', '{closure}'],
            'closure in a method, PHP 8.4' => [
                'App\\Jobs\\Import->{closure:App\\Jobs\\Import::handle():41}',
                'App\\Jobs\\Import->{closure}',
            ],
            'closure in a method, PHP 8.3' => ['App\\Jobs\\Import->App\\Jobs\\{closure}', 'App\\Jobs\\Import->{closure}'],
            'static closure in a method, PHP 8.3' => ['App\\Jobs\\Import::App\\Jobs\\{closure}', 'App\\Jobs\\Import::{closure}'],
            'closure in a closure, PHP 8.4' => ['{closure:{closure:/srv/app/a.php:5}:7}', '{closure}'],
            'anonymous class' => ["class@anonymous\0/srv/releases/41/app/handler.php:8\$0->run", 'class@anonymous->run'],
            'anonymous subclass' => ["App\\Base@anonymous\0/srv/app/handler.php:8\$1f::make", 'App\\Base@anonymous::make'],
            'anonymous class on Windows' => ["class@anonymous\0C:\\app\\handler.php:8\$0->run", 'class@anonymous->run'],
            'closure in an anonymous class, PHP 8.4' => [
                "class@anonymous\0/srv/app/a.php:8\$0->{closure:class@anonymous\0/srv/app/a.php:8\$0::run():9}",
                'class@anonymous->{closure}',
            ],
            'closure in an anonymous class, PHP 8.3' => ["class@anonymous\0/srv/app/a.php:8\$0->{closure}", 'class@anonymous->{closure}'],
            'method' => ['App\\Jobs\\Import->handle', 'App\\Jobs\\Import->handle'],
            'function' => ['App\\import_orders', 'App\\import_orders'],
            'main' => ['<main>', '<main>'],
        ];
    }

    /**
     * @dataProvider namesAsPhpReportsThem
     */
    public function testFunctionNamesAreTheSameOnEveryPhpVersionAndDeployPath($reported, $expected)
    {
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);

        $frame = Capture::buildSingleFrame($client, '/srv/releases/41/app/handler.php', 5, $reported);

        $this->assertSame($expected, $frame['function']);
    }

    public function testClosureAndAnonymousClassFramesOfARealStackTrace()
    {
        $recorded = new \ArrayObject();
        $client = $this->recorderClient($recorded);

        $closure = function () {
            throw new \RuntimeException('closure failed');
        };
        $anonymous = new class {
            public function run()
            {
                throw new \LogicException('anonymous class failed');
            }
        };
        foreach ([$closure, [$anonymous, 'run']] as $callable) {
            try {
                $callable();
            } catch (\Exception $e) {
                $client->captureException($e);
            }
        }

        $this->assertCount(2, $recorded);
        $closureFrames = $recorded[0]['exception']['values'][0]['stacktrace']['frames'];
        $this->assertSame(self::class . '->{closure}', end($closureFrames)['function']);
        $anonymousFrames = $recorded[1]['exception']['values'][0]['stacktrace']['frames'];
        $this->assertSame('class@anonymous->run', end($anonymousFrames)['function']);

        foreach ($recorded as $event) {
            foreach ($event['exception']['values'][0]['stacktrace']['frames'] as $frame) {
                $this->assertStringNotContainsString("\0", (string) $frame['function']);
                $this->assertStringNotContainsString(__DIR__, (string) $frame['function']);
            }
        }
    }

    public function testAClosureInsideTheSdkIsStillNotAnApplicationFrame()
    {
        $client = new Client(null, ['ingestKey' => 'ing_abc123']);

        foreach (['Cronitor\\Client->Cronitor\\{closure}', 'Cronitor\\Client->{closure:Cronitor\\Client::job():431}'] as $reported) {
            $frame = Capture::buildSingleFrame($client, __FILE__, 5, $reported);
            $this->assertSame('Cronitor\\Client->{closure}', $frame['function']);
            $this->assertFalse($frame['in_app']);
        }
        foreach (['Cronitor\\{closure}', '{closure:Cronitor\\helper():12}'] as $reported) {
            $frame = Capture::buildSingleFrame($client, __FILE__, 5, $reported);
            $this->assertSame('{closure}', $frame['function']);
            $this->assertFalse($frame['in_app']);
        }
    }
}
