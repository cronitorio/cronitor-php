<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Scheduler\ScheduleProvisioner;
use Cronitor\Laravel\Scheduler\ScheduledTaskResolver;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;

class ScheduleProvisionerTest extends TestCase
{
    public function testBuildMonitorsFromScheduleEvents(): void
    {
        $config = new Repository([
            'cronitor' => [
                'monitor_defaults' => [
                    'notify' => ['ops-team'],
                    'group' => 'platform-jobs',
                ],
                'ignored_tasks' => [],
            ],
        ]);

        $resolver = new ScheduledTaskResolver($config);
        $provisioner = new ScheduleProvisioner($config, $resolver);

        $schedule = new class {
            public function events(): array
            {
                return [
                    new class {
                        public function getSummaryForDisplay(): string
                        {
                            return 'reports:daily';
                        }

                        public function getExpression(): string
                        {
                            return '0 6 * * *';
                        }
                    },
                ];
            }
        };

        $monitors = $provisioner->buildMonitors($schedule);

        $this->assertCount(1, $monitors);
        $this->assertSame('job', $monitors[0]['type']);
        $this->assertSame('schedule-reports-daily', $monitors[0]['key']);
        $this->assertSame('reports:daily', $monitors[0]['name']);
        $this->assertSame('0 6 * * *', $monitors[0]['schedule']);
        $this->assertSame(['ops-team'], $monitors[0]['notify']);
        $this->assertSame('platform-jobs', $monitors[0]['group']);
    }
}
