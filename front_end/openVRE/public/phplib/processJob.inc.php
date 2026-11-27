<?php

use OpenVRE\K8sSession;
use OpenVRE\Launcher;
use OpenVRE\LoggerFactory;
use OpenVRE\NotFoundException;
use OpenVRE\ProcessK8s;
use OpenVRE\ProcessSGE;
use OpenVRE\ProcessSlurm;


function getJobProcessLogger()
{
    static $logger = null;

    if ($logger === null) {
        $logger = LoggerFactory::getLogger('Job process interface');
    }

    return $logger;
}


function execJob($workDir, $shFile, $queue, $jobManager, $cpus = 1, $mem = 0, $jobOptions = array())
{
    getJobProcessLogger()->info("Start job submission via SGE");

    if (is_null($_SESSION['internalUserId'])) {
        getJobProcessLogger()->error("User ID not found in session.");
        LoggerFactory::getPersistentLogger()->error("User ID {userId} not found in session.", array('userId' => $_SESSION['internalUserId']));
        throw new NotFoundException("User ID not found in session.");
    }

    if (!file_exists($shFile)) {
        getJobProcessLogger()->error("Shell script file does not exist: $shFile");
        LoggerFactory::getPersistentLogger()->error("Shell script file {shFile} does not exist", array('shFile' => $shFile));
        throw new NotFoundException("Shell script file does not exist: $shFile");
    }

    if (!is_dir($workDir)) {
        getJobProcessLogger()->error("Working directory does not exist: $workDir");
        LoggerFactory::getPersistentLogger()->error("Working directory {workDir} does not exist", array('workDir' => $workDir));
        throw new NotFoundException("Working directory does not exist: $workDir");
    }

    $queue = $queue ?: $GLOBALS['queueTask'];
    if (empty($queue)) {
        getJobProcessLogger()->error("Queue not provided.");
        throw new NotFoundException("Queue not provided.");
    }

    $jobname = $_SESSION['internalUserId'] . "#" . basename($shFile);

    switch ($jobManager) {
        case "docker_SGE":
            getJobProcessLogger()->debug("Submitting job via docker_SGE. Parameters: shFile=$shFile, workDir=$workDir, queue=$queue, jobname=$jobname, cpus=$cpus, mem=$mem");
            $process = new ProcessSGE($shFile, $workDir, $queue, $jobname, $cpus, $mem);
            break;
        case "Slurm_Singularity":
            $remote_system = $_REQUEST['sites']['site_list'][0];
            $user = getUserById($_SESSION['userId']);
            $userSecretsId = $user->getSecretsId();
            getJobProcessLogger()->debug("Submitting job via Slurm_Singularity to $remote_system. Parameters: shFile=$shFile, workDir=$workDir");
            $process = new ProcessSlurm($shFile, $workDir, $userSecretsId, $remote_system);
            break;
        case "kubernetes_native":
            $schedUrl = getenv("OPENVRE_K8S_SCHEDULER_URL") ?: "";
            $schedHost = $schedUrl !== ""
                ? (string)(parse_url($schedUrl, PHP_URL_HOST) ?: "(parse_failed)")
                : "(not_set)";
            $k8sNs = getenv("OPENVRE_K8S_NAMESPACE") ?: "(env_unset)";
            $jobOptKeys = is_array($jobOptions) && count($jobOptions)
                ? implode(",", array_keys($jobOptions))
                : "(none)";
            getJobProcessLogger()->info(
                "Submitting job via kubernetes_native. Parameters: shFile=$shFile, workDir=$workDir, "
                . "jobname=$jobname, cpus=$cpus, mem=$mem, "
                . "namespace=$k8sNs, scheduler_host=$schedHost, jobOptions_keys=$jobOptKeys"
            );
            $process = new ProcessK8s($shFile,$workDir,$jobname,(int)$cpus,(int)$mem,is_array($jobOptions) ? $jobOptions : []);
            break;
        default:
            $process = new ProcessSGE($shFile, $workDir, $queue, $jobname, $cpus, $mem);
            break;
    }

    if (!$process->status()) {
        $errMesg = "Job submission failed. ErrorSGE: '" . $process->getErr() . "'";
        getJobProcessLogger()->error($errMesg);
        throw new UnexpectedValueException($errMesg);
    }

    $pid = $process->getPid();
    getJobProcessLogger()->info("Process started successfully: PID = $pid");

    return $pid;
}


/**
 * The launcher a job was started with. Callers that know the job pass it; for
 * the others it is read from the saved job. Numeric pids without a saved
 * launcher are SGE jobs, as before.
 */
function jobLauncher($pid, $launcherType = null, $login = null): ?string
{
    if ($launcherType instanceof Launcher) {
        return $launcherType->value;
    }
    if (!empty($launcherType)) {
        return $launcherType;
    }
    $pid = (string)$pid;
    $login = $login ?: ($_SESSION['userId'] ?? null);
    $job = $login ? (getUserJobPid($login, $pid)[$pid] ?? null) : null;
    if (!empty($job['launcher'])) {
        return $job['launcher'];
    }
    if (is_numeric($pid)) {
        return Launcher::SGE->value;
    }
    return null;
}


function getRunningJobInfo($pid, $launcherType = null)
{
    if (is_null($pid)) {
        getJobProcessLogger()->error("Job ID not found in session.");
        throw new NotFoundException("Job ID not found in session.");
    }

    $launcherType = jobLauncher($pid, $launcherType);
    switch ($launcherType) {
        case Launcher::SGE->value:
        case Launcher::docker_SGE->value:
        case Launcher::docker_SGE_EGA->value:
            return (new ProcessSGE())->getRunningJobInfo($pid);
        case Launcher::kubernetes_batch->value:
            return (new ProcessK8s())->getRunningJobInfo($pid);
        case Launcher::kubernetes_interactive->value:
            return (new K8sSession())->getRunningJobInfo($pid);
        case Launcher::slurm->value:
            return (new ProcessSlurm())->getRunningJobInfo($pid);
    }
    getJobProcessLogger()->error("Cannot monitor job '$pid' of type '$launcherType'. Launcher not implemented.");
    throw new UnexpectedValueException("Cannot monitor job '$pid' of type '$launcherType'. Launcher not implemented.");
}


function getPidFromOutfile($outfile)
{
    $pid = 0;
    $SGE_updated = getUserJobs($_SESSION['internalUserId']);
    foreach ($SGE_updated as $data) {
        $outs = is_array($data['out']) ? $data['out'] : array($data['out']);
        if (in_array($outfile, $outs)) {
            return $data['_id'];
        }
    }

    return $pid;
}

// cancel job given its output file
function delJobFromOutfiles($outfiles)
{
    if (!is_array($outfiles)) {
        $outfiles = array($outfiles);
    }
    if (count($outfiles) == 0)
        return 1;

    $SGE_updated = getUserJobs($_SESSION['internalUserId']);

    foreach ($outfiles as $outfile) {
        $pid = getPidFromOutfile($outfile);
        if ($pid) {
            //get dependencies of the selected job
            $pids = array($pid);
            $jobInfo =  getRunningJobInfo($pid);
            if (isset($jobInfo['jid_successor_list'])) {
                foreach (explode(",", $jobInfo['jid_successor_list']) as $pidSucc) {
                    $succInfo = getRunningJobInfo($pidSucc);
                    if ($succInfo)
                        array_push($pids, $pidSucc);
                }
            }
            //foreach job, cancel and delete associated files
            foreach ($pids as $pid) {
                try {
                    delJob($pid);
                } catch (Exception $e) {
                    $_SESSION['errorData']['Error'][] = "Cannot delete " . basename($outfile) . " task.";
                    continue;
                }

                //delete job associated files
                $files = array();
                $jobType = (isset($SGE_updated[$pid]['log']) ? basename($SGE_updated[$pid]['log']) : "");
                if (preg_match('/^PP_/', $jobType)) {
                    $files[] = $SGE_updated[$pid]['log'];
                } else {
                    if (!is_array($SGE_updated[$pid]['out']))
                        $files[] = $SGE_updated[$pid]['out'];
                    else
                        $files  = $SGE_updated[$pid]['out'];
                    $files[] = $SGE_updated[$pid]['log'];
                }

                foreach ($files as $fn) {
                    $rfn = $GLOBALS['userDataDir'] . "/$fn";
                    $ofn = $GLOBALS['filesCol']->findOne(array('_id' => $fn));
                    if (!empty($ofn)) {
                        try {
                            deleteGSFileBNS($fn);
                        } catch (Exception $e) {
                            getJobProcessLogger()->error("Job " . basename($outfile) . " deleted. But errors occured while cleaning temporal files." . $e);
                            continue;
                        }
                    }
                    if (is_file($rfn) && !unlink($rfn)) {
                        $_SESSION['errorData']['SGE'][] = "Cannot unlink $rfn" . error_get_last()["message"];
                    }
                }
            }
        } else {
            $_SESSION['errorData']['SGE'][] = "Cannot find job information for '" . basename($outfile) . "'.  &nbsp;<a href=\"workspace/workspace.php\">[ OK ]</a>";
        }
    }
    return 1;
}

function delJob($pid, $launcherType = null, $login = null)
{
    if (empty($pid)) {
        getJobProcessLogger()->error("Job ID not provided.");
        throw new NotFoundException("Job ID not provided.");
    }
    $launcherType = jobLauncher($pid, $launcherType, $login);
    $login = $login ?: $_SESSION['userId'];

    if ($launcherType === Launcher::kubernetes_interactive->value) {
        list($ok, $msg) = (new K8sSession())->stop($pid);
        if (!$ok) {
            getJobProcessLogger()->error("delJob kubernetes_interactive pid=$pid failed: $msg");
            throw new UnexpectedValueException("Cannot stop interactive session [id = $pid]. $msg");
        }
        $_SESSION['errorData']['Info'][] = "Interactive session stopped.";
        delUserJob($login, $pid);
        return true;
    }

    // cancel job
    if ($launcherType == Launcher::SGE->value || $launcherType == Launcher::docker_SGE->value) {
        list($stopped, $msg) = (new ProcessSGE())->stop($pid);
    } elseif ($launcherType == Launcher::kubernetes_batch->value) {
        list($stopped, $msg) = (new ProcessK8s())->stop($pid);
    } else {
        getJobProcessLogger()->error("Cannot delete job of type '$launcherType' [id = $pid]. Launcher not implemented.");
        throw new UnexpectedValueException("Cannot delete job of type '$launcherType' [id = $pid]. Launcher not implemented.");
    }

    $jobUser = getUserById($login)?->getLastJobs()[$pid] ?? null;
    if ($jobUser && ($jobUser['job_type'] ?? '') === "interactive") {
        return false;
    }

    if ($stopped === false) {
        getJobProcessLogger()->error("Cannot delete $launcherType job [id = $pid]. Error: $msg");
        throw new UnexpectedValueException("Cannot delete $launcherType job [id = $pid]. Error: $msg");
    }

    $_SESSION['errorData']['Info'][] = "Job successfully cancelled";
    LoggerFactory::getPersistentLogger()->info("Job {pid} successfully cancelled", array('pid' => $pid));

    // Give qdel time to take effect. The scheduler's DELETE is already done
    // when it returns, so Kubernetes Jobs need no wait.
    if ($launcherType != "kubernetes_batch") {
        sleep(15);
    }
    return true;
}


// Queue stdout/stderr files of a job. SGE and Slurm write them as job_output.log / job_error.log in the execution dir
function getJobStdoutFile(array $job): ?string
{
    return getJobQueueLogFile($job, 'stdout_file', "job_output.log");
}

function getJobStderrFile(array $job): ?string
{
    return getJobQueueLogFile($job, 'stderr_file', "job_error.log");
}

function getJobQueueLogFile(array $job, string $key, string $defaultName): ?string
{
    if (!empty($job[$key])) {
        return $job[$key];
    }
    $executionDir = $job['executionDirectories']['executionDir'] ?? null;

    return $executionDir ? rtrim($executionDir, '/') . "/" . $defaultName : null;
}
