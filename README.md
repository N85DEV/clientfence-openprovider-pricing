# Openprovider Dynamic Pricing for ClientFence

Set registration, renewal and transfer prices from your own Openprovider wholesale costs. The extension calculates net margin after payment fees and processing costs. Staff can review each recommendation, approve selected changes or enable daily updates for individual TLD operations.

**Version 0.1.1 starts in Review.** No registrar is selected and no operations are enrolled. The extension has no Openprovider domain transaction functions. It never activates a TLD or changes an invoice.

## Download

**[Download the installer ZIP](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.1/Oppricing-0.1.1.zip)** · [SHA-256 checksums](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.1/SHA256SUMS) · [Release notes](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/tag/v0.1.1)

| File | Who needs it |
| --- | --- |
| [Oppricing-0.1.1.zip](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.1/Oppricing-0.1.1.zip) | Administrators. Extract at the ClientFence root. The archive contains only `modules/Oppricing/`. |
| [Source archive](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.1/clientfence-openprovider-pricing-0.1.1-source.zip) | Developers. Includes the source, documentation, build script and tests. Keep outside the web root. |
| [SHA256SUMS](https://github.com/N85DEV/clientfence-openprovider-pricing/releases/download/v0.1.1/SHA256SUMS) | Anyone verifying the two packaged downloads. GitHub's automatically generated source snapshots use different checksums. |

## Before you install

- Check the [compatibility matrix](COMPATIBILITY.md). The packaged module was tested on clean ClientFence 1.0.68, 1.0.71 and 1.0.72 installations.
- Use 64-bit PHP 8.3 or later with BCMath, cURL, Intl and the extensions required by your ClientFence release. Use an InnoDB database and the existing ClientFence cron.
- Start on a private test installation with a sandbox registrar and synthetic domains. Back up your configuration, database and current TLD prices.
- Use an encrypted Openprovider registrar record already configured in ClientFence. The module never asks for a second password.

## First setup

1. [Verify the ZIP and extract it](INSTALL.md#verify-and-extract). Check for `modules/Oppricing/manifest.json` under the folder containing your existing `modules` directory.
2. In **Extensions > Overview**, activate **Openprovider dynamic pricing**. Grant the required [staff permissions](CONFIGURATION.md#authority).
3. Open **Domain Registration > Registrars** and check the chosen account's **Test Mode**. Under **TLDs and prices**, set native scheduled pricing to **Off** for this registrar. Leave the regular ClientFence cron running.
4. Open the **Settings** (cog) link beside Openprovider dynamic pricing or **Extensions > Openprovider pricing > Configuration**. Select that registrar, keep **Review** and enter your actual fees, margin, rounding and change threshold. Save.
5. Choose **Sync now**. Check the displayed account, environment, currency and timestamp. Use **TLD rules** to opt in one assigned test TLD and select the operations you want. Sync again.
6. Inspect the original and proposed prices, fee breakdown, profit and any warnings. The preview alone does not update prices. [Complete the first dry run](INSTALL.md#first-dry-run) before approving changes.

For a calculator check, enter a cost of 10.00, payment fee of 4%, processing of 1.50, a 10% target and a 0.50 increment, with no VAT or currency conversion. The result is **13.50**, including a 0.54 payment fee and 1.46 net profit (10.81%). See [the worked examples](PRICING.md).

## What changes

| Mode | Scheduled behaviour |
| --- | --- |
| **Off** | Skips scheduled pricing and blocks writes. A bound account can still run a manual preview. |
| **Review** | Checks costs daily. Staff must approve any eligible change. |
| **Automatic** | Applies eligible changes only after explicit staff authorisation. Changes above the configured threshold still require approval. |

The extension checks native price locks, TLD identity, assignment, activation, terms, currency, tax and current price before writing. Free transfers, premium or promotional quotes, ambiguous terms and stale inputs are held. A custom checkout price policy may restrict the installation to previews.

**Check customer impact before enabling Automatic.** A cart can reprice, future standard renewals can change and later registration years use the renewal field. Existing negotiated overrides, issued invoices and stored quote lines are preserved. Grouped payments and external checkout rules require separate validation.

## Guides

- [Installation, verification and upgrades](INSTALL.md)
- [Configuration, staff permissions, filters, controls and rollback](CONFIGURATION.md)
- [Pricing formulas and examples](PRICING.md)
- [Compatibility, registrar requests and customer impact](COMPATIBILITY.md)
- [Monitoring and troubleshooting](runbook.md) · [Uninstall](UNINSTALL.md)
- [Architecture](plan.md) · [Tests and package build](tests/README.md) · [Release checklist](RELEASE-CHECKLIST.md) · [Changelog](change-log.md)

When reporting a problem, include the module version, ClientFence version, PHP version, database type and a sanitised description. Keep credentials, API responses, customer names, wholesale prices, screenshots of private settings and exported CSV files out of public issues.
