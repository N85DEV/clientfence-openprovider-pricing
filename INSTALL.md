# Download and install Openprovider Dynamic Pricing

Start on a private test site. Activation starts the module in **Review** without a selected account or enrolled TLDs. A manual sync never publishes a price.

## Download

Use the [v0.1.0 release](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/tag/v0.1.0). Save these two files in the same local folder outside the web root.

- [Oppricing-0.1.0.zip](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.0/Oppricing-0.1.0.zip) is the installer.
- [SHA256SUMS](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.0/SHA256SUMS) lists the release file hashes.

The [developer archive](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.0/clientfence-openprovider-pricing-0.1.0-source.zip) contains tests, documentation and the build script. GitHub also offers source snapshots. Only the installer belongs in the application. An administrator using the prebuilt ZIP needs no Composer or Node.js build.

## Prerequisites

- Confirm your [ClientFence compatibility](COMPATIBILITY.md), including any derivative checkout code. Use a private non-production copy to validate behaviour before considering live use.
- Use a 64-bit PHP runtime meeting both ClientFence's requirements and PHP 8.3 or later, with BCMath, cURL, Intl and the normal ClientFence extensions. Use a transactional MySQL-compatible database with InnoDB and connection-scoped named locks. The extension requires the normal ClientFence schema, its shared DBAL/PDO connection and table creation and migration privileges.
- Preserve a database backup, current TLD price export, registrar assignments, locks, settings and versioned code. Ensure staff mail routing is private. A domain can be billed or repriced independently of the extension.
- Use an existing encrypted Openprovider registrar record configured in ClientFence for the intended environment. Keep separate sandbox and production records. Test mode must match the account. Do not put API credentials in the module, source tree, cron, shell arguments or browser.
- Confirm that the account can authenticate and read TLD and domain prices. Use the least privileged access the provider supports. The module requests no transaction permissions. Reusing an existing account does not narrow its upstream privileges.
- Check the existing registrar price sync setting. **Only one scheduled price writer may own an account.** The module refuses both notify and apply modes on the selected registrar. Any change to existing site configuration needs the site operator's approval. Do not turn on another price importer or use native manual apply for the same rows.

## Verify and extract

Verify the exact installer entry against a checksum obtained from the official release. Stop on a mismatch or unexpected archive contents.

**Linux**

```sh
grep '  Oppricing-0\.1\.0\.zip$' SHA256SUMS | sha256sum --check -
unzip -Z1 Oppricing-0.1.0.zip
```

**macOS**

```sh
grep '  Oppricing-0\.1\.0\.zip$' SHA256SUMS | shasum -a 256 --check
unzip -Z1 Oppricing-0.1.0.zip
```

**Windows PowerShell**

```powershell
$zip = 'Oppricing-0.1.0.zip'
$line = @(Get-Content -LiteralPath '.\SHA256SUMS' | Where-Object { $_ -match '^[0-9a-f]{64}  Oppricing-0\.1\.0\.zip$' })
if ($line.Count -ne 1 -or (Get-FileHash -Algorithm SHA256 -LiteralPath $zip).Hash -ne $line[0].Substring(0, 64)) {
    throw 'Installer checksum missing or incorrect.'
}
'Installer checksum verified'
```

Check that every file is under `modules/Oppricing/`. Locate your ClientFence root by its `load.php` file and existing `modules` directory. For an existing `modules/Oppricing` directory, follow [Upgrade](#upgrade). For a first installation choose one method.

### File manager or SFTP

Extract the installer on your own computer. Inside the extracted `modules` folder, upload only the **Oppricing** directory to the server's existing **modules** directory. Preserve the upper-case O. Avoid nesting it inside a second `modules` or `Oppricing` directory.

### Linux or macOS shell

Set `CLIENTFENCE_ROOT` to the absolute path of your test installation. From the directory containing the verified installer, run the following first-install check and extraction.

```sh
(
    set -eu
    test -n "$CLIENTFENCE_ROOT"
    test -f "$CLIENTFENCE_ROOT/load.php"
    test -d "$CLIENTFENCE_ROOT/modules"
    test ! -e "$CLIENTFENCE_ROOT/modules/Oppricing"
    unzip -n Oppricing-0.1.0.zip -d "$CLIENTFENCE_ROOT"
    test -f "$CLIENTFENCE_ROOT/modules/Oppricing/manifest.json"
    echo 'Module files are in place.'
)
```

## Activate and grant access

1. Confirm `modules/Oppricing/manifest.json` exists with that exact case. Match the ownership and read permissions of the adjacent modules.
2. Sign in to the staff area. In **Extensions > Overview**, find **Openprovider dynamic pricing** and select **Activate**. ClientFence runs the migrations and registers the cron listener. No core edits are needed.
3. Grant the [staff permissions](CONFIGURATION.md#authority) on the appropriate staff group. Module access and **View** are required to see costs. Configuration and manual sync also need the native **Manage TLDs** permission. Restrict approval, automation, rollback and export separately.
4. Open **Extensions > Openprovider pricing**. Verify Review mode, no selected account and no approved changes. If the entry is missing, check the module folder, activation, staff role and current session.

## Configure Openprovider

1. Open **Domain Registration > Registrars**. Choose your existing Openprovider sandbox record. If you need one, use **New Domain Registrar** and configure it through ClientFence's native registrar form. Keep API credentials out of the module, project files and issue reports.
2. Check **Enable Test Mode** is **Yes** on the sandbox record. Keep a separate record with **No** for production. Ensure the provider allows access from the correct server IP and permits login and price reads.
3. Open **TLDs and prices** on the chosen registrar and check its scheduled pricing mode. Only **Off** allows the module to take ownership. Coordinate any handover with the current pricing operator. The general domain **Sync** tab controls separate functions, including expiry checks. Leave the standard cron running.
4. In **Extensions > Openprovider pricing > Configuration**, select the sandbox account. Check your currency, payment fees, processing basis, target net margin, optional caps, FX buffer and review threshold. Keep **Review** and save. The module reads the encrypted registrar record without asking for a second password.

## First dry run

1. Verify the displayed account, environment, operating mode and store currency.
2. Leave everything unenrolled for the first **Sync now**. Assigned active TLDs may show indicative figures. They remain locked. **New extensions** lists catalogue candidates and has no activation button.
3. Choose one assigned synthetic sandbox TLD in **TLD rules** and select the allowed actions. Only enable renewals when the selected environment may receive the matching existing name labels for read-only verification. Never use customer data in a sandbox clone.
4. Press **Sync now**. Check the latest completed time, original and proposed prices, currency and per-term evidence. Compare the native TLD fields with the backup. Manual sync must not write a price, even in Automatic.
5. Verify a staff account with only view permission cannot export, configure, sync or approve. Confirm that the client area has no cost data. Test the alert template with a private mail sink.
6. Check the normal ClientFence cron is running as documented in the [cron guide](https://clientfence.com/docs/maintenance/cron/). The module listens to `onAfterAdminCronRun` and starts at most one scheduled run per registrar and environment in 86,400 seconds. Further cron ticks resume incomplete work. Do not create a second cron entry or invoke production cron merely to test this module.

Try the [calculator example](PRICING.md#worked-case) and compare the displayed profit after fees. Read [customer impact](COMPATIBILITY.md#impact-before-enabling-automatic) before changing a live catalogue. Switching to a production account clears enrolments. Repeat the preview in Review. **Review selected > Apply these prices** writes real prices. **Automatic** requires a separate acknowledgement. Neither action is needed to complete installation.

## Upgrade

Switch the module Off and let an active request finish. Back up the module tables and code. Test the new archive against a disposable restore, inspect its file list, then replace only this module's files as one release. Use ClientFence's native extension upgrade path. Check migration checkpoint, listener count, staff controls, account and enrolments. Revalidate prices with a fresh Review run. Reactivation or upgrade clears previous automatic authorisation. If validation fails, keep the extension off and use the [recovery procedure](runbook.md).
