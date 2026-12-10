<?php

namespace Cronitor\Tests\Laravel;

use Cronitor\Laravel\Scheduler\ScheduledTaskResolver;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase;

class ScheduledTaskResolverTest extends TestCase
{
    public function testResolvesDefaultScheduleKeyAndSchedule(): void
    {
        $config = new Repository([
            'cronitor' => [
                'ignored_tasks' => [],
            ],
        ]);

        $resolver = new ScheduledTaskResolver($config);

        $task = new class {
            public string $description = 'Nightly Reports';
            public string $expression = '0 2 * * *';

            public function getSummaryForDisplay(): string
            {
                return $this->description;
            }

            public function getExpression(): string
            {
                return $this->expression;
            }
        };

        $resolved = $resolver->resolve($task);

        $this->assertSame('schedule-nightly-reports', $resolved['key']);
        $this->assertSame('Nightly Reports', $resolved['summary']);
        $this->assertSame('0 2 * * *', $resolved['schedule']);
    }

    public function testIgnoreBehavior(): void
    {
        $config = new Repository([
            'cronitor' => [
                'ignored_tasks' => ['schedule-db-backup'],
            ],
        ]);

        $resolver = new ScheduledTaskResolver($config);

        $task = new class {
            public function getSummaryForDisplay(): string
            {
                return 'db:backup';
            }

            public function getExpression(): string
            {
                return '0 1 * * *';
            }
        };

        $resolved = $resolver->resolve($task);

        $this->assertSame('schedule-db-backup', $resolved['key']);
        $this->assertTrue($resolver->isIgnored($resolved));
    }
}
