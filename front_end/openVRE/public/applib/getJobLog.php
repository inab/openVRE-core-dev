<?php

/**
 * Show a job log to an administrator: a registered log file (fn=<file id>) or
 * the log of a running job (pid=<pid>&user=<user id>).
 */

require __DIR__ . "/../../config/bootstrap.php";

redirectAdminOutside();


function jobLogPathFromRequest(): string
{
	if (!empty($_REQUEST['fn'])) {
		$log = getGSFile_fromId((string) $_REQUEST['fn'], "", 1);
		if (is_null($log) || !isAdminOnlyFile($log)) {
			throw new UnexpectedValueException("Job log not found.");
		}
		return $GLOBALS['userDataDir'] . "/" . $log['path'];
	}

	if (!empty($_REQUEST['pid']) && !empty($_REQUEST['user'])) {
		$user = getUserById((string) $_REQUEST['user']);
		$job = is_null($user) ? null : ($user->getLastJobs()[$_REQUEST['pid']] ?? null);
		if (empty($job['executionDirectories']['executionLogFile'])) {
			throw new UnexpectedValueException("Job not found or without log.");
		}
		return $job['executionDirectories']['executionLogFile'];
	}

	throw new UnexpectedValueException("No job log requested.");
}


$logPath = resolveReadablePath(jobLogPathFromRequest());
if (!is_file($logPath)) {
	throw new UnexpectedValueException("Job log not found in disk.");
}

getJobLogsLogger()->info("Administrator " . $_SESSION['internalUserId'] . " read job log '" . fromAbsPath_toPath($logPath) . "'");

header("Content-Type: text/plain; charset=utf-8");
header("X-Content-Type-Options: nosniff");
header("Content-Disposition: inline; filename=" . basename($logPath));
header("Content-Length: " . filesize($logPath));
readfile($logPath);
