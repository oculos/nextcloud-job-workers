<?php

/**
 * Nextcloud background job worker loop.
 *
 * Runs due background jobs continuously, like `occ background-job:worker`, with
 * the same per-job steps and clean-up as Nextcloud's cron, plus:
 *
 * - --min-interval=S: a job that is not a one-off (QueuedJob) is not checked again
 *   for S seconds after it ran. Many jobs use an interval of 1 second, meaning
 *   "every cron run"; in a continuous loop, they would otherwise run every second.
 * - --exclude=A,B: run all job classes except these (e.g. those with their own pool).
 * - --maintenance-window: outside Nextcloud's maintenance window
 *   (maintenance_window_start), run only time-sensitive jobs, as cron does.
 *
 * Usage (as the owner of config/config.php):
 *   php -f worker.php -- --nextcloud=/var/www/nextcloud [--classes=A,B | --exclude=A,B]
 *       [--min-interval=60] [--interval=1] [--stop-after=3600] [--maintenance-window]
 *       [--once] [--verbose]
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

const EXIT_OK = 0;
const EXIT_USAGE = 2;
// Nextcloud not ready (maintenance mode, upgrade needed): systemd retries later
const EXIT_NOT_READY = 75;

$opts = getopt('', [
	'nextcloud:', 'classes::', 'exclude::', 'min-interval::', 'interval::',
	'stop-after::', 'maintenance-window', 'once', 'verbose',
]);
if ($opts === false || !isset($opts['nextcloud']) || !is_file($opts['nextcloud'] . '/lib/base.php')) {
	fwrite(STDERR, "usage: php -f worker.php -- --nextcloud=<dir> [options]\n");
	exit(EXIT_USAGE);
}

$list = static function (string $name) use ($opts): array {
	$value = isset($opts[$name]) && is_string($opts[$name]) ? $opts[$name] : '';
	return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
};
$int = static function (string $name, int $default) use ($opts): int {
	if (!isset($opts[$name]) || !is_string($opts[$name])) {
		return $default;
	}
	if (!preg_match('/^\d+$/', $opts[$name])) {
		fwrite(STDERR, "worker.php: --$name must be a number of seconds\n");
		exit(EXIT_USAGE);
	}
	return (int)$opts[$name];
};

$includeClasses = $list('classes');
$excludeClasses = $list('exclude');
$minInterval = $int('min-interval', 0);
$interval = max(1, $int('interval', 1));
$stopAfter = $int('stop-after', 0);
$useWindow = isset($opts['maintenance-window']);
$once = isset($opts['once']);
$verbose = isset($opts['verbose']);

if ($includeClasses && $excludeClasses) {
	fwrite(STDERR, "worker.php: use either --classes or --exclude, not both\n");
	exit(EXIT_USAGE);
}

$log = static function (string $message): void {
	fwrite(STDOUT, $message . PHP_EOL);
};

// Bootstrap Nextcloud as cron.php does
$nextcloud = rtrim($opts['nextcloud'], '/');
require_once $nextcloud . '/lib/versioncheck.php';
require_once $nextcloud . '/lib/base.php';

use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\Server;
use OCP\Util;
use Psr\Log\LoggerInterface;

$config = Server::get(IConfig::class);
if (!$config->getSystemValueBool('installed', false)) {
	fwrite(STDERR, "worker.php: Nextcloud is not installed\n");
	exit(EXIT_USAGE);
}
if (Util::needUpgrade() || $config->getSystemValueBool('maintenance', false)) {
	$log('Nextcloud is in maintenance mode or needs an upgrade; not running jobs');
	exit(EXIT_NOT_READY);
}
if (posix_getuid() !== fileowner(\OC::$configDir . 'config.php')) {
	fwrite(STDERR, "worker.php: must run as the owner of config/config.php\n");
	exit(EXIT_USAGE);
}
if (\OCP\Server::get(\OCP\IAppConfig::class)->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'none') {
	fwrite(STDERR, "worker.php: background jobs are disabled\n");
	exit(EXIT_USAGE);
}
@set_time_limit(0);

$jobList = Server::get(IJobList::class);
$db = Server::get(IDBConnection::class);
$logger = Server::get(LoggerInterface::class);
$tempManager = Server::get(ITempManager::class);
$setupManager = interface_exists(\OCP\Files\ISetupManager::class)
	? Server::get(\OCP\Files\ISetupManager::class)
	: Server::get(\OC\Files\SetupManager::class);
// Job statistics (Nextcloud 33+); optional
$jobRuns = class_exists(\OC\BackgroundJob\JobRuns::class) ? Server::get(\OC\BackgroundJob\JobRuns::class) : null;
$jobClassesRegistry = class_exists(\OC\BackgroundJob\JobClassesRegistry::class)
	? Server::get(\OC\BackgroundJob\JobClassesRegistry::class) : null;

// Load all apps and use a memory session, as cron does
Server::get(\OCP\App\IAppManager::class)->loadApps();
try {
	Server::get(\OCP\ISession::class)->close();
	$session = Server::get(\OC\Session\CryptoWrapper::class)->wrapSession(new \OC\Session\Memory());
	Server::get(\OC\Security\CSRF\TokenStorage\SessionStorage::class)->setSession($session);
	Server::get(\OC\User\Session::class)->setSession($session);
	Server::get(\OC\Authentication\LoginCredentials\Store::class)->setSession($session);
} catch (\Throwable $e) {
	$logger->warning('Job worker could not set up a memory session: ' . $e->getMessage(), ['app' => 'cron']);
}

// Stop after the current job on SIGTERM / SIGINT
$stop = false;
if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
	$handler = static function () use (&$stop): void {
		$stop = true;
	};
	pcntl_signal(SIGTERM, $handler);
	pcntl_signal(SIGINT, $handler);
}

// Unlock the current job if PHP dies (e.g. memory exhausted), as cron does
$currentJob = null;
register_shutdown_function(static function () use (&$currentJob, $jobList, $logger): void {
	$error = error_get_last();
	if ($error === null || !($currentJob instanceof IJob)) {
		return;
	}
	$logger->error('Uncaught error when running job ' . $currentJob->getId() . ': ' . $error['message'], ['app' => 'cron']);
	$jobList->unlockJob($currentJob);
});

/** Whether only time-sensitive jobs may run now (outside the maintenance window), as in cron */
$onlyTimeSensitive = static function () use ($config, $useWindow): bool {
	if (!$useWindow) {
		return false;
	}
	$startHour = $config->getSystemValueInt('maintenance_window_start', 100);
	if ($startHour > 23) {
		return false;
	}
	$hour = (int)(new \DateTime('now', new \DateTimeZone('UTC')))->format('G');
	$endHour = $startHour + 4;
	if ($startHour <= 20) {
		return $hour < $startHour || $hour > $endHour;
	}
	return $hour > $endHour - 24 && $hour < $startHour;
};

/** Job classes to ask for: the included ones, or all present ones minus the excluded ones */
$classesCache = null;
$classesCheckedAt = 0;
$jobClasses = static function () use ($includeClasses, $excludeClasses, $db, &$classesCache, &$classesCheckedAt): ?array {
	if ($includeClasses) {
		return $includeClasses;
	}
	if (!$excludeClasses) {
		return null;
	}
	if ($classesCache === null || time() - $classesCheckedAt >= 60) {
		$query = $db->getQueryBuilder();
		$result = $query->selectDistinct('class')->from('jobs')->executeQuery();
		$present = [];
		while (($row = $result->fetch()) !== false) {
			$present[] = (string)$row['class'];
		}
		$result->closeCursor();
		$classesCache = array_values(array_diff($present, $excludeClasses));
		$classesCheckedAt = time();
	}
	return $classesCache;
};

/** Do not check this job before $next (shared with cron and other workers) */
$postponeUntil = static function (IJob $job, int $next) use ($db): void {
	$query = $db->getQueryBuilder();
	$query->update('jobs')
		->set('last_checked', $query->createNamedParameter($next, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
		->where($query->expr()->eq('id', $query->createNamedParameter($job->getId())))
		->andWhere($query->expr()->lt('last_checked', $query->createNamedParameter($next, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
	$query->executeStatement();
};

/** Do not check this job again for $minInterval seconds */
$postpone = static function (IJob $job) use ($minInterval, $postponeUntil): void {
	if ($minInterval <= 0 || $job instanceof QueuedJob) {
		return;
	}
	if ($job instanceof TimedJob && $job->getInterval() >= $minInterval) {
		return; // Nextcloud already postpones it until it is due
	}
	$postponeUntil($job, time() + $minInterval);
};

if ($verbose) {
	$log(sprintf('Job worker started: %s, min interval %ds, %s%s',
		$includeClasses ? 'classes ' . implode(', ', $includeClasses)
			: ($excludeClasses ? 'all classes except ' . implode(', ', $excludeClasses) : 'all classes'),
		$minInterval,
		$useWindow ? 'maintenance window respected' : 'maintenance window ignored',
		$stopAfter ? ", stopping after {$stopAfter}s" : ''));
}

$startedAt = time();
while (!$stop && (!$stopAfter || time() - $startedAt < $stopAfter)) {
	$classes = $jobClasses();
	$job = $classes === [] ? null : $jobList->getNext($onlyTimeSensitive(), $classes);
	if ($job === null) {
		if ($once) {
			$log('No job is due');
			break;
		}
		sleep($interval);
		continue;
	}

	// The job list hands out a timed job once its interval is reached, but the job
	// only runs once the interval is exceeded. In that boundary second the job would
	// be handed out again and again without running: postpone it to when it will run.
	if ($job instanceof TimedJob && time() - $job->getLastRun() <= $job->getInterval()) {
		$jobList->unlockJob($job);
		$postponeUntil($job, $job->getLastRun() + $job->getInterval() + 1);
		continue;
	}

	$currentJob = $job;
	$jobClass = get_class($job);
	$log('Running job ' . $jobClass . ' with ID ' . $job->getId());

	memory_reset_peak_usage();
	$jobRunId = ($jobRuns && $jobClassesRegistry) ? $jobRuns->started($jobClassesRegistry->getId($jobClass)) : null;
	$startTime = microtime(true);
	$job->start($jobList);
	$timeSpent = microtime(true) - $startTime;
	if ($jobRunId !== null) {
		$jobRuns->finished($jobRunId, (int)($timeSpent * 1000), (int)(memory_get_peak_usage() / 1024));
	}

	// Clean-up, as cron and occ background-job:worker do
	$setupManager->tearDown();
	$tempManager->clean();
	if ($db->inTransaction()) {
		$db->rollBack();
		$logger->warning('Background job ' . $jobClass . ' left a transaction open; rolled back', ['app' => 'cron']);
	}

	$jobList->setLastJob($job);
	$jobList->unlockJob($job);
	$postpone($job);
	$currentJob = null;

	if ($verbose) {
		$log(sprintf('Job %s done in %.2fs', $job->getId(), $timeSpent));
	}
	if ($once) {
		break;
	}
}

error_clear_last();
exit(EXIT_OK);
