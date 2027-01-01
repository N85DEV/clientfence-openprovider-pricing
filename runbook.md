# Operations and validation

Use the existing ClientFence admin area and cron. Keep backups, test copies, API responses and pricing exports private. For a first installation, follow the [download and setup guide](INSTALL.md).

## Release qualification

- Compared upstream releases with the [documented integration boundaries](COMPATIBILITY.md).
- Verified clean upstream release archives against their release asset digests. Tested with 64-bit PHP 8.4.29, BCMath, cURL and Intl, plus a dedicated local MariaDB 11.8.10 instance using a private Unix socket.
- Ran [the test harness](tests/README.md). Coverage includes 396 calculation, policy and transport assertions and 149 native assertions per release across ClientFence 1.0.68, 1.0.71 and 1.0.72. The private staff DOM smoke test used jsdom 26.1.0. The extension activated and uninstalled in disposable sites. The ZIP harness verifies 8,213, 8,264 and 8,321 original files respectively against their pre-installation hashes.
- The read-only Openprovider sandbox probe reconciled account-specific catalogue prices with individual registration, renewal and transfer quotes. It used synthetic labels, held free transfers and made no registrar transactions.
- Isolated installations used synthetic data. Sandbox price verification was a separate read-only check. A target site needs its own verification of checkout, settlement and renewal policies.
- Staff email rendering and permission targeting were checked. Outbound email was intercepted. Calendar timing was exercised through timestamps, hook discovery and duplicate invocations. A real browser, external delivery and an elapsed 24-hour operating interval remain site-specific checks.

| Upstream release | Release archive SHA-256 |
| --- | --- |
| 1.0.68 | `802928b71931a75dd8004aba8b94fb776a8b27a2956e417a0f51b2b9e436f115` |
| 1.0.71 | `6a9210b1eb0328389614328a9c9bf07dad22ef85584b444abf03efe6dde26055` |
| 1.0.72 | `e927435a90925dba916732e30db24f10c5975ecf1f2c98b5ec72215f44a54ee8` |

## Monitoring

Check the selected account, environment, mode, most recent run status and last complete sync in **Openprovider pricing**. A complete scan can contain held or failed rows. Review the counts and filter by status. The dashboard reports the last complete run separately from the current attempt.

The hook starts a scheduled attempt at most once per 24 hours per registrar and environment, including after a settings edit. It resumes work in short slices using the existing ClientFence cron. A manual request continues from the browser and can be resumed by another tick while scheduling is enabled. The original actor is retained. A manually started run never becomes an automatic publish. A long individual HTTP call can outlast a slice. Allow sufficient PHP and proxy timeouts and ensure the portfolio fits inside the freshness window.

A provider cooldown pauses manual and scheduled requests for the same registrar account and environment, even after a settings save. Wait until the earlier of the provider deadline and one hour after the failed run finished. Older records without a finish time use the run start. Historical messages may show the original, longer deadline. The daily schedule still applies after the cooldown expires.

The module holds a database advisory lock per installation for each slice, settings change and decision. Price applications use transactional row locks and validated read-back. No transaction spans provider calls. Keep the database session on a single server and connection. Avoid transaction-pooling middleware which loses session locks.

## Troubleshooting and recovery

| Symptom | Action |
| --- | --- |
| Account cannot be selected | Verify the native encrypted record, test flag and price sync mode. Never copy a password into a module field. |
| Run incomplete or failed | Check the native cron health, outbound HTTPS trust, API permissions, catalogue integrity and retry timestamp. A later manual refresh can be used after recovery. |
| Currency or tax warning | Verify a unique default currency, conversion direction, reliable rate timestamp and supported tax configuration. Never change customer tax settings merely to clear a warning. |
| Review required | Open the TLD history. Resolve premium exposure, promotion, term evidence, price caps or unsupported checkout first. Approve only actionable exceptions. |
| Price changed since preview | Keep the external edit. Run a fresh scan and review the new baseline. |
| Unexpected result or disabled staff account | Switch Off or deactivate. Review audit evidence and native TLD state. Obtain authorisation for any corrective price change. |
| Upgrade problem | Keep scheduling off. Restore the previous module and compatible module tables from a coordinated private backup. Avoid rolling the whole billing database back over newer orders. |

Use **Review** and a fresh scan to assess a reversal. The rollback preview is bound to the current evidence, price, settings revision and staff member. An unsafe result stays blocked. Use [uninstall instructions](UNINSTALL.md) to remove the extension safely. The module never purges historical costs or audit records. Monitor database growth and agree a private retention policy before long-term operation.

Use [the release checklist](RELEASE-CHECKLIST.md) after upgrades. Record the actual version, archive checksum, checks, unresolved warnings and authorisation separately from the release artefact.
