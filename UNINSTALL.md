# Stopping and removing the extension

## Stop safely

1. In **Openprovider pricing > Configuration**, choose **Switch off**. Wait for the current slice to release its database lock and confirm the mode. If the UI is unavailable, disable the extension through the native extension manager and investigate before reactivation.
2. If earlier retail decisions must be reversed, do so **before removal**. Use Review, a fresh sync, the relevant TLD history and **Preview rollback**. Only confirm a result that satisfies current costs and caps. A later manual edit or changed assignment requires an independent review. Switch Off again afterwards.
3. Export any authorised evidence to private storage and back up the six module tables. Record current TLD assignments, terms, price locks, native price sync setting and approved retail prices.

## Native removal

Deactivate **Openprovider dynamic pricing** in ClientFence. Verify its after-cron listener is gone. Use the native **Uninstall** operation when permanent removal is intended. ClientFence removes the module folder and its migration checkpoint. The module resets its settings to unbound Review, clears automatic authority and records the uninstall. It leaves the following tables for private audit retention.

| Table | Contents |
| --- | --- |
| `oppricing_state` | Current unbound settings and revision |
| `oppricing_run` | Run status, actor, cursor and retry timing |
| `oppricing_catalogue` | Timestamped account costs by TLD |
| `oppricing_work` | Resumable verification evidence |
| `oppricing_proposal` | Original inputs, decisions and calculations |
| `oppricing_audit` | Configuration and price decision history |

Uninstall does not automatically restore old prices, re-enable native sync, remove the registrar, edit an invoice or purge financial records. A reinstallation begins unbound in Review and uses a fresh scope when an account is selected. Earlier retained evidence remains in the database. A separate authorised retention decision is needed for any permanent data purge.

## Completion checks

Confirm the extension and listener are absent, the migration checkpoint is gone, and the TLD and invoice snapshots still match the intended state. If another price manager is to take over, verify ownership and review its proposed changes separately before enabling it.
