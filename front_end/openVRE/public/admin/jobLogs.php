<?php

/**
 * Job logs of all users (admin only). Logs are hidden from their owners; see
 * phplib/jobLogs.inc.php.
 */

require __DIR__ . "/../../config/bootstrap.php";

redirectAdminOutside();

const JOB_LOGS_PAGE_SIZE = 500;


/**
 * Most recent registered job logs, with their owner and job.
 */
function listJobLogs(): array
{
	$metas = $GLOBALS['filesMetaCol']->find(
		array('$or' => array(array('adminOnly' => true), array('data_type' => JOB_LOG_DATA_TYPE))),
		array('projection' => array('job' => 1, 'tool' => 1))
	);
	$jobById = array();
	foreach ($metas as $meta) {
		$jobById[$meta['_id']] = $meta['job'] ?? array("tool" => $meta['tool'] ?? null);
	}
	if (!$jobById) {
		return array();
	}

	$files = $GLOBALS['filesCol']->find(
		array('_id' => array('$in' => array_keys($jobById))),
		array('sort' => array('mtime' => -1), 'limit' => JOB_LOGS_PAGE_SIZE, 'projection' => array('path' => 1, 'owner' => 1, 'mtime' => 1, 'size' => 1))
	);

	$logs = array();
	foreach ($files as $file) {
		$logs[] = $file + array("job" => $jobById[$file['_id']]);
	}

	return $logs;
}


/**
 * Login of each owner (internal user id) of the given logs.
 */
function jobLogOwners(array $logs): array
{
	$owners = array();
	foreach (array_unique(array_column($logs, 'owner')) as $internalId) {
		$user = getUsersByFilter(array('internalId' => $internalId))->toArray()[0] ?? null;
		$owners[$internalId] = is_null($user) ? $internalId : $user->get_id();
	}

	return $owners;
}


$logs = listJobLogs();
$owners = jobLogOwners($logs);

?>

<?php require "../htmlib/header.inc.php"; ?>

<body class="page-header-fixed page-sidebar-closed-hide-logo page-content-white page-container-bg-solid page-sidebar-fixed">
	<div class="page-wrapper">

		<?php require "../htmlib/top.inc.php"; ?>
		<?php require "../htmlib/menu.inc.php"; ?>

		<div class="page-content-wrapper">
			<div class="page-content">
				<div class="page-bar">
					<ul class="page-breadcrumb">
						<li>
							<span>Admin</span>
							<i class="fa fa-circle"></i>
						</li>
						<li>
							<span>Job Logs</span>
						</li>
					</ul>
				</div>
				<h1 class="page-title"> Job Logs
					<small>Logs of the users' executions, hidden from the users</small>
				</h1>

				<div class="row">
					<div class="col-md-12">
						<div class="portlet light portlet-fit bordered">
							<div class="portlet-body">
								<?php if (!$logs) { ?>
									<p>No job logs registered yet.</p>
								<?php } else { ?>
									<p>Showing the <?php echo count($logs); ?> most recent job logs (up to <?php echo JOB_LOGS_PAGE_SIZE; ?>).</p>
									<table class="table table-striped table-hover table-bordered">
										<thead>
											<tr>
												<th scope="col"> User </th>
												<th scope="col"> Tool </th>
												<th scope="col"> Execution </th>
												<th scope="col"> Log </th>
												<th scope="col"> Date </th>
												<th scope="col"> Size </th>
												<th scope="col"> Actions </th>
											</tr>
										</thead>
										<tbody>
											<?php foreach ($logs as $log) { ?>
												<tr>
													<td><?php echo htmlspecialchars($owners[$log['owner']] ?? $log['owner']); ?></td>
													<td><?php echo htmlspecialchars((string) ($log['job']['tool'] ?? "")); ?></td>
													<td><?php echo htmlspecialchars((string) ($log['job']['execution'] ?? basename(dirname($log['path'])))); ?></td>
													<td><?php echo htmlspecialchars(basename($log['path'])); ?></td>
													<td><?php echo is_object($log['mtime']) ? $log['mtime']->toDateTime()->format("Y-m-d H:i:s") : ""; ?></td>
													<td><?php echo (int) ($log['size'] ?? 0); ?> B</td>
													<td>
														<a class="btn btn-xs green" target="_blank" href="applib/getJobLog.php?fn=<?php echo urlencode($log['_id']); ?>">
															<i class="fa fa-file-text-o"></i> View</a>
													</td>
												</tr>
											<?php } ?>
										</tbody>
									</table>
								<?php } ?>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>

		<?php
		require "../htmlib/footer.inc.php";
		require "../htmlib/js.inc.php";
		?>
