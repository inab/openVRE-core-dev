<?php

/**
 * Read access to workspace files served by path or by id: users only reach
 * their own data directory, and job logs only administrators.
 */


/**
 * Real path of a requested file (absolute or relative to the users data
 * directory), if it lies inside the area the logged user can read: their own
 * data directory, or the whole users data directory for administrators.
 */
function resolveReadablePath(string $requested): string
{
	$candidate = str_starts_with($requested, "/") ? $requested : $GLOBALS['userDataDir'] . "/" . $requested;
	$real = realpath($candidate);

	$base = canReadJobLogs()
		? realpath($GLOBALS['userDataDir'])
		: realpath($GLOBALS['userDataDir'] . "/" . $_SESSION['internalUserId']);

	if ($real === false || $base === false || !str_starts_with($real, rtrim($base, "/") . "/")) {
		getJobLogsLogger()->warning("User " . ($_SESSION['internalUserId'] ?? "?") . " denied access to path '$requested'");
		throw new UnexpectedValueException("File '" . basename($requested) . "' not found or not accessible.");
	}

	return $real;
}


/**
 * Refuse access to job logs for non-administrators.
 *
 * @param array $file database record of the file (data and/or metadata), if known
 */
function assertCanReadFile(string $path, array $file = array()): void
{
	if (canReadJobLogs()) {
		return;
	}
	if (isAdminOnlyFile($file) || ($path !== "" && isJobLogPath($path))) {
		getJobLogsLogger()->warning("User " . ($_SESSION['internalUserId'] ?? "?") . " denied access to job log '$path'");
		throw new UnexpectedValueException(JOB_LOG_MSG_ADMIN_ONLY);
	}
}


/**
 * tar options leaving out the job logs of a folder for non-administrators:
 * the default log names and the admin-only files registered in the folder.
 */
function jobLogTarExcludes(string $folderId = ""): string
{
	if (canReadJobLogs()) {
		return "";
	}
	$names = array_merge(array($GLOBALS['tool_log_file']), JOB_LOG_LAUNCHER_FILES);
	$folder = $folderId === "" ? null : getGSFile_fromId($folderId, "onlyData");
	foreach ($folder['files'] ?? array() as $childId) {
		$child = getGSFile_fromId($childId);
		if (!is_null($child) && isAdminOnlyFile($child)) {
			$names[] = basename($child['path']);
		}
	}

	return implode(" ", array_map(fn($name) => "--exclude=" . escapeshellarg($name), $names)) . " ";
}

