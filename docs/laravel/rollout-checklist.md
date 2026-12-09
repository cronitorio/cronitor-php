# Rollout Checklist

## Pre-production

1. If your application previously opted out of `cronitor/laravel` auto-discovery via `"extra.laravel.dont-discover": ["cronitor/laravel"]` in `composer.json`, update it to `"cronitor/cronitor-php"` instead.
2. Enable package in staging with `CRONITOR_ENABLED=true`.
3. Run `php artisan cronitor:sync --dry-run` and review monitor keys/schedules.
4. Run `php artisan cronitor:sync` and verify monitors appear in Cronitor.

## Production cutover

1. Deploy package and config.
2. Run `php artisan cronitor:sync` as part of deploy.
3. Verify scheduler and queue worker logs for telemetry transport warnings.
4. Confirm new monitors show "waiting for first ping" until execution occurs.

## Post-rollout

1. Add ignored task/job entries for low-value noise (`ignored_jobs`, `ignored_tasks`).
2. Tune default monitor attributes in `monitor_defaults` (for example `notify` and `group`).
