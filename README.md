# Nextcloud background job workers

Run Nextcloud's background jobs continuously, in pools of systemd-managed workers, instead of only every 5 minutes from cron.

By default, Nextcloud's background jobs run when `cron.php` is called, usually every 5 minutes, one run at a time. Everything waits for the next run: an AI task, a calendar reply in the Mail app, a file scan, a notification. On a large instance, a single run also has to work through a long queue alone.

Nextcloud has a command that runs jobs in a loop: `occ background-job:worker`. This repository turns it into a small queue-worker setup:

- **Pools of workers.** A `general` pool runs any due job. Dedicated pools run only selected job classes, so important jobs never wait behind long ones.
- **Any number of workers per pool**, as systemd instances: `nextcloud-job-worker@general-1`, `@general-2`, …
- **One target** to start and stop all of them, e.g. for upgrades.
- **Recycled processes.** Each worker exits after a set time (1 hour by default) and systemd starts a fresh one. That releases PHP memory and picks up app updates.
- **Clean stops.** On stop, a worker finishes its current job before exiting.

Tested with Nextcloud 35 on Ubuntu 24.04 (PHP 8.3, bash 5.2, systemd 255).

## How it works

`bin/nextcloud-job-worker <pool>-<n>` reads `/etc/nextcloud-job-workers/defaults.conf`, then `<pool>.conf`, and runs:

```
php -f /var/www/nextcloud/occ background-job:worker --stop_after=1h --interval=1 [job classes…]
```

The systemd template `nextcloud-job-worker@.service` runs it as `www-data`, one process per instance. The instance name selects the pool: `general-1` and `general-2` both use `general.conf`.

Workers and cron share the same job table. Each job is reserved by the process that takes it, exactly as with several cron runs, so workers, cron and other workers never run the same job twice. Jobs that may not run in parallel stay serialized.

An idle worker costs little. Nextcloud moves jobs that aren't due yet to their next due time in the database, so a worker with nothing to do runs one small query per `INTERVAL` (1 second by default).

## Installation

As root, from a clone of this repository:

```
install -m 755 bin/nextcloud-job-worker /usr/local/bin/
install -d /etc/nextcloud-job-workers
install -m 644 conf/defaults.conf conf/general.conf conf/taskprocessing.conf /etc/nextcloud-job-workers/
install -m 644 systemd/nextcloud-job-worker@.service systemd/nextcloud-job-workers.target /etc/systemd/system/
systemctl daemon-reload
```

Check `/etc/nextcloud-job-workers/defaults.conf`: the Nextcloud directory and PHP binary. The unit runs as `www-data`. If your web server user differs, use `systemctl edit nextcloud-job-worker@.service` to override `User=` and `Group=`.

Then enable the workers you want and the target:

```
systemctl enable nextcloud-job-worker@general-1 nextcloud-job-worker@general-2
systemctl enable nextcloud-job-worker@taskprocessing-1
systemctl enable --now nextcloud-job-workers.target
```

Check them:

```
systemctl list-units 'nextcloud-job-worker@*'
journalctl -u 'nextcloud-job-worker@*' -f
```

**Keep cron.** Leave Nextcloud's background job mode on *Cron* and keep calling `cron.php` every 5 minutes. With workers running, cron finds little left to do. It stays a safety net if the workers are stopped, and it records the "last background job execution" shown in the admin settings.

## Pools

A pool is a file `/etc/nextcloud-job-workers/<pool>.conf`. Its name may contain letters, digits, `_`, `.` and `-`; a trailing `-<number>` is the instance number. Settings, in bash syntax:

| Setting | Default | Meaning |
|---|---|---|
| `JOB_CLASSES` | `()` = all | Job classes this pool runs. Use single quotes, to keep the backslashes. |
| `STOP_AFTER` | `1h` | Restart the worker after this long (`30s`, `10m`, `2h`). |
| `INTERVAL` | `1` | Seconds to wait before checking again when no job is due. |
| `PHP_ARGS` | `()` | Extra PHP options, e.g. `(-d memory_limit=1G)`. |
| `NEXTCLOUD_DIR` | `/var/www/nextcloud` | Nextcloud installation. |
| `PHP` | `/usr/bin/php` | PHP binary. |

Included pools:

- **`general.conf`:** all jobs, like `cron.php`.
- **`taskprocessing.conf`:** AI tasks: `OC\TaskProcessing\SynchronousBackgroundJob`. With a worker here, Nextcloud Assistant answers within seconds instead of after the next cron run.
- **`mail.conf`** (example, not installed by the commands above): the Mail app's mailbox sync and calendar-reply processing.

To find a job's class name: `sudo -u www-data php occ background-job:list`.

A dedicated pool guarantees capacity for its classes, but those jobs can still be picked up by `general` workers and cron too. That's fine and intended.

## Sizing

- **Start small.** One or two `general` workers replace cron for most instances. Add AI workers in line with how many tasks your AI backend handles at once.
- **Large instances:** add `general` workers while jobs fall behind. Watch for jobs whose last run lags far behind their interval in `occ background-job:list`, or for a growing queue of AI tasks. Each worker is one PHP process with one database connection, so the database's connection limit and the PHP memory per process set the upper bound.
- **Separate long jobs from short ones.** A worker is busy for as long as its current job runs: file scans, preview generation, large mail syncs. Give short, latency-sensitive jobs their own pool, e.g. task processing or notifications, so they don't wait behind long ones.

## What workers don't change

- **Job intervals.** A job that runs at most once an hour still runs at most once an hour; workers only remove the wait for the next cron run. Some intervals are configurable, for example the Mail app's mailbox sync: `occ config:app:set mail app.mail.background-sync-interval --value=900`.
- **Excluding classes.** `background-job:worker` can include job classes but not exclude them, so a `general` pool runs everything.
- **Error reporting.** A failing job is logged in Nextcloud's log, not by the worker.

## Upgrades and maintenance

Stop the workers before upgrading Nextcloud or apps, and start them afterwards:

```
systemctl stop nextcloud-job-workers.target
# … occ upgrade, app updates …
systemctl start nextcloud-job-workers.target
```

Stopping waits for running jobs to finish, at most 10 minutes (`TimeoutStopSec`). If you forget: in maintenance mode, the `occ` worker command isn't available, so workers exit and systemd retries every 10 seconds until maintenance mode ends.

## Migrating a single AI worker

If you already run a unit such as `nextcloud-ai-worker@.service` from Nextcloud's documentation, replace it:

```
systemctl disable --now 'nextcloud-ai-worker@1'
systemctl enable --now nextcloud-job-worker@taskprocessing-1
```

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
