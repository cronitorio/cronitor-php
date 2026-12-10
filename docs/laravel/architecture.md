# Architecture: Cronitor Laravel Integration

## Objectives

1. Make scheduled monitors visible immediately after deploy.
2. Keep runtime telemetry lightweight and resilient.
3. Avoid runtime discovery complexity.

## Provisioning-first model

## Deploy-time sync

- Command: `cronitor:sync`
- Source of truth: Laravel scheduler definitions (`Schedule::events()`).
- Output: Cronitor job monitors with stable keys and cron schedules.

This is the step that produces dashboard entries with schedule data and initial "waiting for first ping" status.

## Runtime telemetry

### Scheduled task telemetry

- `ScheduledTaskStarting` -> `run`
- `ScheduledTaskFinished` -> `complete`
- `ScheduledTaskFailed` -> `fail`

### Queue job telemetry

- `JobProcessing` -> `run`
- `JobProcessed` -> `complete`
- `JobFailed` -> `fail`

Both pipelines are fail-safe: telemetry transport errors are swallowed so app runtime is not blocked.

## Key design decisions

1. No queue runtime discovery cache.
2. Sync and telemetry are separate concerns.
3. Scheduler sync runs explicitly during deployment.
