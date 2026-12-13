# Market Staff activation migration recovery

The activation migration contains separate DDL operations: it adds activation
columns to `market_staff`, then creates `market_staff_activation_tokens`.
MySQL may retain the first operation if the second one fails. Do not blindly
rerun or roll back the migration after any failure.

## If the migration command fails

1. Stop immediately. Do not run `migrate`, rerun the migration, roll back, or
   manually delete columns, tables, or records.
2. Keep the application release that depends on the new schema from being
   enabled until recovery is reviewed.
3. Confirm the pre-migration backup is available. Record the migration error
   and preserve the database state for inspection.
4. Use read-only inspection to compare migration history and schema:

   ```powershell
   php artisan migrate:status
   php artisan db:table market_staff
   php artisan db:table market_staff_activation_tokens
   ```

   Inspect the Staff activation columns, token-table columns, indexes, and
   foreign key in the configured database. Do not display credentials or
   activation tokens.
5. If only some expected objects exist, leave them and prepare a reviewed,
   forward-only corrective migration that adds or completes only the missing
   schema. Preserve all records and verify types, defaults, indexes, and
   constraints before execution.
6. If all expected objects exist but migration history still says Pending,
   validate the complete schema first and obtain explicit approval for a
   reviewed migration-history reconciliation. Do not edit the `migrations`
   table by hand or mark the migration complete based only on table existence.
7. If migration history says Ran but any expected object is missing, use a
   separately reviewed, forward-only corrective migration. Do not roll back.
8. Resume deployment only after the corrective action and read-only schema
   verification have both been reviewed and approved.

## Clean-state execution

Only when inspection confirms the migration is still Pending and none of its
activation columns or token table exist should it be considered a clean first
execution. Require an approved backup and separate explicit approval before
running the migration. Afterward, verify the migration status, both table
schemas, indexes, and foreign key. If any step fails, return to the stop-and-
inspect procedure above.
