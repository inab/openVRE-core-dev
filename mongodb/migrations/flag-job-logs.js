// Flag the job logs registered before logs became admin-only.
//
// Until then, only the logs of failed jobs were registered, as visible files
// with data_type "data_log". Logs that were never registered are already
// protected by name (see front_end/openVRE/public/phplib/jobLogs.inc.php) and
// are registered as admin-only when their job finishes.
//
// Safe to run more than once. Usage, from the repository root:
//   docker exec -i <mongo container> mongosh -u <user> -p <password> --authenticationDatabase <db> <db> < mongodb/migrations/flag-job-logs.js

const result = db.filesMetadata.updateMany(
  {
    adminOnly: { $ne: true },
    $or: [
      { data_type: "data_log" },
      { data_type: "job_log" },
      { description: "Job log file" }
    ]
  },
  { $set: { data_type: "job_log", visible: false, adminOnly: true } }
);

print(`Job logs flagged as admin-only: ${result.modifiedCount}`);
