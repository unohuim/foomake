# Current production PostgreSQL recovery point

The owner manages production backups and has authorized the Referrals rollout without backup verification. Historical business-data recovery is outside this rollout. This procedure is available when the owner wants a current database recovery point.

Use the existing backup service if one is configured. If it is unavailable, run the command below from the active production Laravel release using its normal service account and configuration. It uses the live PostgreSQL primary, creates a custom-format dump outside the release tree in the account’s private `~/.foomake-recovery` directory, checks the archive contents, and tests reading the full archive. The command prints only a verification receipt. Retain the archive in the approved backup location. Share the receipt, with no credentials or archive contents.

The command was rehearsed on disposable PostgreSQL and the archive restored successfully into a separate disposable database. The printed receipt is available for the owner’s backup records.

```bash
php artisan tinker --execute='
$connection = \Illuminate\Support\Facades\DB::connection();
if ($connection->getDriverName() !== "pgsql") { throw new \RuntimeException("Expected the live PostgreSQL connection."); }
$cfg = $connection->getConfig();
$current = $connection->selectOne("SELECT current_database() AS db, pg_is_in_recovery()::int AS replica", [], false);
if ((int) $current->replica !== 0 || $current->db !== ($cfg["database"] ?? null) || !is_string($cfg["host"] ?? null)) {
    throw new \RuntimeException("The effective PostgreSQL primary could not be verified.");
}
$home = getenv("HOME");
$isolated = getenv("FM_RECOVERY_DIRECTORY");
if ((!is_string($home) || !str_starts_with($home, "/")) && !$isolated) { throw new \RuntimeException("No absolute home directory."); }
$path = $isolated ?: $home."/.foomake-recovery";
umask(0077);
if (!is_dir($path) && !mkdir($path, 0700, false)) { throw new \RuntimeException("Recovery directory unavailable."); }
$root = realpath($path);
$base = realpath(base_path());
$parent = dirname($base);
$deployment = basename($parent) === "releases" ? dirname($parent) : $base;
if (!$root || !is_writable($root) || (fileperms($root) & 0077) !== 0
    || $root === $deployment || str_starts_with($root, $deployment.DIRECTORY_SEPARATOR)) {
    throw new \RuntimeException("The recovery directory must be private and outside the deployment.");
}
$temp = tempnam($root, "pending-");
if (!$temp || dirname($temp) !== $root) { throw new \RuntimeException("Cannot safely allocate the dump."); }
$target = $root."/foomake-".gmdate("Ymd-His")."-".bin2hex(random_bytes(4)).".pgcustom";
try {
    $process = new \Symfony\Component\Process\Process(
        ["pg_dump", "--no-password", "--format=custom", "--file=".$temp, "--dbname=".$current->db],
        null, ["PGHOST" => $cfg["host"], "PGPORT" => (string) ($cfg["port"] ?? 5432),
            "PGUSER" => (string) ($cfg["username"] ?? ""), "PGPASSWORD" => (string) ($cfg["password"] ?? ""),
            "PGSSLMODE" => (string) ($cfg["sslmode"] ?? "prefer")],
        null, 180
    );
    $process->run();
    if (!$process->isSuccessful() || $process->getErrorOutput() !== "") {
        throw new \RuntimeException("PostgreSQL dump failed or reported warnings. Check the local backup service.");
    }
    $list = new \Symfony\Component\Process\Process(["pg_restore", "--list", $temp], null, null, null, 60);
    $list->run();
    $toc = $list->getOutput();
    $required = ["users", "tenants", "iq_referrals_launch_catalog", "iq_wordpress_directory_observations"];
    if (!$list->isSuccessful() || array_filter($required, fn ($table) => !preg_match("/\\bTABLE DATA \\S+ ".preg_quote($table, "/")." /", $toc))) {
        throw new \RuntimeException("The archive inventory is incomplete.");
    }
    $check = new \Symfony\Component\Process\Process(["pg_restore", "--exit-on-error", "--file=/dev/null", $temp], null, null, null, 180);
    $check->run();
    $digest = hash_file("sha256", $temp);
    if (!$check->isSuccessful() || !$digest || !rename($temp, $target)) {
        throw new \RuntimeException("The archive could not be verified.");
    }
    echo json_encode(["backup_verified_at_utc" => gmdate(DATE_ATOM), "sha256" => $digest,
        "archive_bytes" => filesize($target), "archive_name" => basename($target), "verified_tables" => $required], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if (is_file($temp)) { unlink($temp); }
}'
```

For launch durability verification, compare the existing diagnostic marker across the normal GitHub-triggered deployment. Recover the missing bindings and directory snapshots using the [production persistence runbook](production-persistence-investigation.md). Keep the production database and current Stripe objects in place.
