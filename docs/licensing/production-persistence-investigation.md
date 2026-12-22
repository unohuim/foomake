# Production PostgreSQL persistence investigation

Production returned eight stored Referrals Pro Price mappings on a successful preparation request. Later requests returned zero. A separate readback showed a December 19 WordPress.org bootstrap observation after a successful December 22 production sync. The same Stripe seller verified both times. Review the actual database target and deployment wiring before reattaching provider mappings or changing billing settings.

GitHub's two enabled push hooks, 636636489 and 646416398, send the same `main` revision to distinct deployment destinations. Both acknowledged the examined pushes. Their acknowledgments prove delivery only. Verify each hook's target site, branch filter, domain and deploy script in the existing deployment configuration. The repository has no production deploy script, backup inventory or database restore history. Its checked-in catalog migrations insert missing records. The production runbook's older MySQL assumption has been superseded by the observed PostgreSQL runtime.

## Read-only comparison

Run the GitHub `Prepare Referrals Pro Stripe catalog` workflow with mode `persistence`. It samples three independent HTTPS requests without contacting Stripe or changing database records. On the production host, run `php artisan iq:inspect-production-persistence` from each target's active release. Use the actual web, queue and scheduler runtime users and their normal environment injection. A console process launched as the worker user measures that configured runtime. Also compare the live supervisor process configuration and scheduler execution records to establish which release and environment the actual processes use.

Compare outputs from each serving host, the worker and the scheduler before and after one normal GitHub-triggered deployment. Match `app_key_tag` first, then compare read and write `cluster`, `server`, `database`, `database_role`, `relations`, `in_recovery` and the observed catalog and directory timestamps. A null cluster fingerprint means the database role cannot read the optional cluster identifier. A matching application key is required for fingerprint comparisons. Server identity also changes when PostgreSQL restarts. An unchanged logical database name alone cannot establish which database served a request.

Collect the following privately from the deployment operator. Include names or identifier fingerprints only, and redact secrets, connection URLs and customer data.

1. Map both hook IDs to deployment sites and document the live domain, origin or upstream membership, active release and deployed revision for each target. Record which target handles the scheduler, queue and the public HTTPS origin.
2. Compare the effective `DB_CONNECTION`, `DB_URL` presence and precedence, host, port, database, search path, read/write routing and read-replica state for every runtime. Verify environment linking and cache creation in release setup. Share the relevant deployment and worker configuration lines with values redacted.
3. Review both deploy scripts and PostgreSQL maintenance jobs for database selection, seed or import, snapshot creation or restore, schema recreation, destructive migration commands and release-specific databases. Retrieve the backup and restore audit history for the demonstrated UTC windows. PostgreSQL restores are not authorized by this investigation.
4. Identify the authoritative database with the recovery owner before changing routing or disabling a deployment hook. Preserve current and divergent copies. Verify a current backup and separate restore rehearsal. Then compare the same stored records across separate public requests, the actual supervised worker, a scheduled run and a normal code deployment. Record both catalog and historical download and keyword observations.

Keep live sales closed until those checks pass. A successful manual sync proves collection only. Verify a scheduler-origin run and its retained historical rows separately. Database routing, private storage, signing trust, Stripe billing and the recorded Stable artifact all precede the single launch approval.

## Single committed marker

The optional `persistence-mark` workflow inserts one fixed diagnostic observation in the same PostgreSQL table as directory statistics. Its reserved plugin identifier and record kind cannot appear in the publisher portfolio, totals, keyword history or sync status. A repeat runs an insert-if-absent and cannot overwrite the timestamp. The next HTTP request and the console command read the marker from both configured database routes. Report a missing marker and compare fingerprints before repeating any write. This probe never updates a billing, merchant or existing analytics record.
