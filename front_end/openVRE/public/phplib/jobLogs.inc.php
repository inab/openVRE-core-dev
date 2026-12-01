<?php

/**
 * Job log files (tool log, launcher stdout/stderr).
 *
 * Logs are registered in the database as files of the user's execution
 * folder, so it is known which execution of which user produced them, but
 * they are hidden from the user's workspace and only administrators can read
 * them. Users follow their jobs through the progress messages instead.
 */

use OpenVRE\LoggerFactory;


const JOB_LOG_DATA_TYPE = "job_log";
// default stdout/stderr names of the SGE and Slurm launchers
const JOB_LOG_LAUNCHER_FILES = array("job_output.log", "job_error.log");
const JOB_LOG_MSG_ADMIN_ONLY = "Job log files are only available to administrators.";


function getJobLogsLogger()
{
	static $logger = null;

	if ($logger === null) {
		$logger = LoggerFactory::getLogger('Job logs');
	}

	return $logger;
}


/**
 * Whether the logged user can read job logs.
 */
function canReadJobLogs(): bool
{
	static $isAdmin = null;

	if ($isAdmin === null) {
		$isAdmin = !empty($_SESSION['userId']) && checkAdmin();
	}

	return $isAdmin;
}


/**
 * Absolute paths of the log files of a job.
 */
function jobLogPaths(array $job): array
{
	$paths = array(
		$job['executionDirectories']['executionLogFile'] ?? "",
		$job['stdout_file'] ?? "",
		$job['stderr_file'] ?? "",
	);
	$paths = array_map(fn($path) => str_starts_with((string) $path, "/") ? $path : $GLOBALS['userDataDir'] . "/" . $path, array_filter($paths));

	return array_values(array_unique($paths));
}


/**
 * Register the logs of a finished job as admin-only files of its execution
 * folder. Logs already registered are flagged as admin-only.
 */
function registerJobLogs(string $projectDir, array $job): void
{
	$jobInfo = array(
		"pid"       => $job['pid'] ?? null,
		"tool"      => $job['toolId'] ?? null,
		"execution" => basename($job['executionDirectories']['executionDir'] ?? ""),
	);
	$meta = array(
		"format"      => "LOG",
		"data_type"   => JOB_LOG_DATA_TYPE,
		"description" => "Job log file",
		"validated"   => true,
		"visible"     => false,
		"adminOnly"   => true,
		"job"         => $jobInfo,
	);

	foreach (jobLogPaths($job) as $logPath) {
		if (!is_file($logPath) || filesize($logPath) === 0) {
			continue;
		}
		$path = fromAbsPath_toPath($logPath);
		try {
			$logId = getGSFileId_fromPath($path);
			if (is_null($logId)) {
				saveResults($projectDir, $path, $meta, $job);
			} else {
				addMetadataToFile($logId, $meta);
			}
		} catch (Exception $e) {
			getJobLogsLogger()->warning("Cannot register job log '$path': " . $e->getMessage());
		}
	}
}


/**
 * Whether a path is a job log, by its name or by its database record.
 */
function isJobLogPath(string $path): bool
{
	$name = basename($path);
	if ($name === $GLOBALS['tool_log_file'] || in_array($name, JOB_LOG_LAUNCHER_FILES, true)) {
		return true;
	}

	$relative = fromAbsPath_toPath($path);
	$file = $GLOBALS['filesCol']->findOne(array('path' => $relative), array('projection' => array('_id' => 1)));
	if (is_null($file)) {
		return false;
	}
	$meta = $GLOBALS['filesMetaCol']->findOne(array('_id' => $file['_id']), array('projection' => array('adminOnly' => 1, 'data_type' => 1)));

	return isAdminOnlyFile($meta ?? array());
}


/**
 * Whether a file record (data and/or metadata) is an admin-only job log.
 */
function isAdminOnlyFile(array $file): bool
{
	return !empty($file['adminOnly']) || ($file['data_type'] ?? null) === JOB_LOG_DATA_TYPE;
}
