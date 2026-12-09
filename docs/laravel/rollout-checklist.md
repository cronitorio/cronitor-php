# Rollout Checklist

## Pre-production

1. Enable package in staging with `CRONITOR_ENABLED=true`.
2. Run `php artisan cronitor:sync --dry-run` and review monitor keys/schedules.
3. Run `php artisan cronitor:sync` and verify monitors appear in Cronitor.

## Production cutover

1. Deploy package and config.
2. Run `php artisan cronitor:sync` as part of deploy.
3. Verify scheduler and queue worker logs for telemetry transport warnings.
4. Confirm new monitors show "waiting for first ping" until execution occurs.

## Post-rollout

1. Add ignored task/job entries for low-value noise (`ignored_jobs`, `ignored_tasks`).
2. Tune default monitor attributes in `monitor_defaults` (for example `notify` and `group`).
