# Spike runbook

Spikes answer one design question each, on real sites, before scaffolding. Spike code is throwaway: it lives on a `spike/…` branch and is never merged. Only the results in this folder are.

## Running one

1. Install the spike as a single-file plugin on the test site, run it, and record the results here (`NN-name.md`), with the issue it closes.
2. No site addresses, logins, IP addresses or keys in the results.

## Generated test data

- Keep generated data under the host's database limit (SiteGround: 1,000 MB per database), counting what is already there. If a test needs more, say so before generating and use a separate database.
- Generate into the site's own tables only through the generator, so it can remove exactly what it made.

## Clean-up (every spike)

1. Remove everything the spike generated, through its own remove step.
2. Run `OPTIMIZE TABLE` on every table it wrote to (deleting rows doesn't return InnoDB's space).
3. Check the database size against the host's limit (on SiteGround, 1,000 MB), for example:

   ```sql
   SELECT ROUND(SUM(data_length + index_length) / 1048576) AS mb
   FROM information_schema.tables WHERE table_schema = DATABASE();
   ```

4. Delete any files and folders it wrote, then deactivate and delete the plugin.
5. Remove any options it added.
