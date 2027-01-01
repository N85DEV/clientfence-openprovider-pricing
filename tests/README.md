# Private verification

The module has no bundled test runner, third-party vendor tree or test endpoint in the installer. Use the source archive outside the web root. Tests described here require no production credentials.

## Fast tests

Run from the source root with 64-bit PHP 8.3 or later, BCMath, cURL, Intl, JSON and ZIP.

```sh
find modules tests bin -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/unit.php
php bin/package.php
php tests/release.php
(cd dist && sha256sum -c SHA256SUMS)
```

The unit suite covers calculation bounds, 280 independent integer-oracle cases, FX, taxable gateway fees, term decomposition, related registration exposure, native renewal caps, scope, catalogue validation, pagination, promotion and premium flags, transient faults, token refresh and malformed responses.

For the DOM smoke test, use Node.js with jsdom 26.1.0 available in a separate development directory. Set `NODE_PATH` to that directory's `node_modules` and run `node tests/ui.cjs`. It exercises the real template JavaScript in a simulated DOM with mock responses. No credentials, browser session or real network calls are involved. It does not establish visual quality or interactive behaviour in a specific browser.

## Native installer matrix

Use an isolated Linux machine or WSL with PHP CLI, the extensions required by the upstream release, GNU coreutils, Bash, rsync, unzip, a MariaDB client and a dedicated private MariaDB instance reachable by Unix socket. Keep the instance isolated from any business data and outgoing mail. Supply a local socket-authenticated lab user with permission to create disposable test schemas. Never run these commands against a production or shared database.

1. Obtain and verify a pristine [ClientFence release](https://github.com/cPFence/clientfence/releases). Extract it privately, retaining `install/sql/structure.sql` and `install/sql/content.sql`. Do not initialise a site in that tree.
2. Build both ZIPs with `php bin/package.php`. Set `MYSQL_UNIX_PORT` to the absolute test socket path, `OPPRICING_TEST_USER` to the local socket user, and `CF_RELEASE` to the absolute release directory. Override `PHP_CLI` if the matching CLI executable is versioned. Keep these variables confined to the lab.
3. Run the following once per release.

```sh
OPPRICING_DISPOSABLE=yes bash tests/native.sh "$CF_RELEASE"
```

The script makes a private temporary copy without the installer, records its original file hashes, extracts the install ZIP, creates an isolated random `oppricing_test_` database, imports the two official SQL seeds and creates a local-only configuration from `config-sample.php`. It never replaces an existing site configuration. The integration suite refuses a database containing staff, clients or an existing Openprovider record. It uses the native installation finalisation marker and native extension activation. The interactive ClientFence web installer is outside this test.

The harness exercises actual DBAL, native extension discovery, permission groups, staff POST dispatch, CSRF enforcement, Twig and staff email rendering. It models provider responses with fixtures and intercepts outgoing staff mail. It proves manual previews, history, CSV, single-operation approvals, overlapping workers, duplicate cron, resuming interrupted manual scans, revoked authority, locks, stale currency rates, edited prices, rollback, account changes, deactivation, upgrade and native uninstall. It compares a reused cart, next renewal, an override, issued invoice and saved quote before and after writes. The checkout guard fixture loads only inside the disposable process.

A passing run must show the native assertion count and the final original-file verification. The harness retains the disposable site and schema for inspection and prints their locations. Retire the isolated environment under your test-data policy. **Native uninstall removes the temporary extension copy** during this test. Never run the harness from an active installation or link the source module into the test tree.

## Opt-in Openprovider sandbox probe

Use only an isolated, initialised sandbox installation with the exact module files and a configured encrypted Openprovider test record. Keep native scheduled sync off for that test record. Assign between one and twenty synthetic active TLDs. Run from the sandbox ClientFence root, with `SOURCE` pointing to the external source directory.

```sh
OPPRICING_SANDBOX=yes php -d zend.exception_ignore_args=1 "$SOURCE/tests/sandbox.php"
```

If several sandbox records exist, set `OPPRICING_SANDBOX_ID` to the selected numeric test record ID. The script refuses a production record. It opens a read-only database transaction and rolls it back, checks a complete active catalogue, then calls price queries with random labels. It never sends an existing customer's domain to the provider. Existing-name verification remains outstanding where a portfolio exists. The report contains counts only.

Check that all assigned extensions were found, that the three minimum-term operation amounts and currencies reconcile, and that risky operations are held. Additional term quotes can make the total number of calls larger than the number of catalogue comparisons. The calculated and held counters can overlap because a locked row can show an indicative calculation. A changed catalogue, unexpected response or blocked context needs investigation. A successful report is evidence for the tested sandbox account and date only.
