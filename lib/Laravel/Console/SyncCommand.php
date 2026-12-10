<?php

namespace Cronitor\Laravel\Console;

use Cronitor\Laravel\Scheduler\ScheduleProvisioner;
use Cronitor\Laravel\Telemetry\TelemetryEmitter;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Throwable;

class SyncCommand extends Command
{
    protected $signature = 'cronitor:sync
        {--dry-run : Show synced monitors without applying changes to Cronitor}';

    protected $description = 'Sync Cronitor monitors from Laravel scheduled tasks';

    public function __construct(private ScheduleProvisioner $provisioner)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        /** @var Schedule $schedule */
        $schedule = $this->laravel->make(Schedule::class);
        $monitors = $this->provisioner->buildMonitors($schedule);

        if (empty($monitors)) {
            $this->info('No scheduled tasks found to sync.');

            return self::SUCCESS;
        }

        if (!(bool) $this->option('dry-run') && !$this->laravel->make(TelemetryEmitter::class)->monitoringEnabled()) {
            $this->warn('Cronitor monitoring is off. Set cronitor.monitoring to true to sync scheduled tasks.');

            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $rows = array_map(function (array $monitor): array {
                return [
                    $monitor['key'],
                    $monitor['schedule'] ?? '',
                ];
            }, $monitors);

            $this->table(['Monitor Key', 'Schedule'], $rows);
            $this->info(sprintf('Dry run complete. %d monitor(s) would be synced.', count($monitors)));

            return self::SUCCESS;
        }

        try {
            $count = $this->provisioner->provision($monitors);
        } catch (Throwable $e) {
            $this->error('Sync failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Synced %d monitor(s) from scheduled tasks.', $count));

        return self::SUCCESS;
    }
}
