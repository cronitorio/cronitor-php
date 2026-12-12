<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Client;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Cronitor\Monitor;
use Cronitor\Transport;
use Illuminate\Config\Repository;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;

class MonitoringOptInTest extends TestCase
{
    private array $sent = [];

    public function testCoreOnlyUpgradeDoesNotPingUntilMonitoringIsOptedIn(): void
    {
        $hits = tempnam(sys_get_temp_dir(), 'cronitor-hits-');
        @unlink($hits);
        $router = tempnam(sys_get_temp_dir(), 'cronitor-sink-');
        file_put_contents($router, '<?php file_put_contents(' . var_export($hits, true) . ', $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); echo "ok";');
        $port = 20000 + random_int(0, 20000);
        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        usleep(500000);

        try {
            $this->app['config']->set('cronitor.api_key', 'api-upgrade');
            $this->app['config']->set('cronitor.ingest_key', 'ing_upgrade');
            $this->app['config']->set('cronitor.ingest_url', "http://127.0.0.1:$port");
            $this->app['config']->set('cronitor.monitoring', null);

            $client = $this->app->make(Client::class);
            $client->setTransport(new Transport(function (string $url, string $body): array {
                $this->sent[] = $url;

                return ['code' => 200, 'headers' => []];
            }));

            $job = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
            $job->method('resolveName')->willReturn('App\\Jobs\\ChargeInvoice');
            $job->method('getJobId')->willReturn('job-1');
            $job->method('attempts')->willReturn(1);
            $mutex = $this->createStub(EventMutex::class);
            $task = new CallbackEvent($mutex, static function (): void {
            });

            Event::dispatch(new JobProcessing('redis', $job));
            Event::dispatch(new ScheduledTaskStarting($task));
            $client->captureException(new \RuntimeException('upgrade check'));

            $pings = file_exists($hits) ? array_filter(explode("\n", file_get_contents($hits))) : [];
            $this->assertSame([], $pings);
            $this->assertCount(1, $this->sent);

            $this->app['config']->set('cronitor.monitoring', true);
            $this->assertTrue($this->app->make(TelemetryEmitter::class)->monitoringEnabled());
            Event::dispatch(new JobProcessing('redis', $job));
            Event::dispatch(new ScheduledTaskStarting($task));

            $pings = file_exists($hits) ? array_values(array_filter(explode("\n", file_get_contents($hits)))) : [];
            $this->assertCount(2, $pings);
        } finally {
            proc_terminate($server);
            proc_close($server);
            @unlink($router);
            @unlink($hits);
        }
    }

    public function testAnIngestKeyAloneSendsPings(): void
    {
        $client = new class (null, ['ingestKey' => 'ing_only']) extends Client {
            public array $pinged = [];

            public function monitor($key)
            {
                $this->pinged[] = $key;

                return new class ($key) extends Monitor {
                    public function ping($params = [])
                    {
                        return true;
                    }
                };
            }
        };
        $config = new Repository(['cronitor' => ['enabled' => true, 'api_key' => null, 'monitoring' => true]]);

        $this->assertTrue((new TelemetryEmitter($config, null, $client))->ping('nightly-export', 'run', 'series-1'));
        $this->assertSame(['nightly-export'], $client->pinged);
    }
}
