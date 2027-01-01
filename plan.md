# Architecture and verification plan

## Scope

Openprovider Dynamic Pricing is a staff-only ClientFence module. It has no site-specific bootstrap, separate background service or change to the registrar adapter. A fresh install has no account, domain list or price permissions enabled. The host provides the database, staff identities, currencies, tax policy and scheduler.

## Components

| Component | Responsibility |
| --- | --- |
| `Host` | Reads ClientFence's encrypted registrar configuration, native sync mode, store settings and TLD records. Calls the native TLD pricing service for a single field. |
| `Provider`, `RetryLater` and `Catalogue` | Limit outbound requests to authentication and the two official pricing reads. Validate decimal amounts, periods, currencies, flags, pagination and provider back-off. |
| `Renewals` | Verify enrolled existing renewal exposure with the selected registrar and retain a digest to detect changed inventory. |
| `Decimal`, `Engine`, `Policy` and `Planner` | Apply a hierarchy of pricing rules, calculate term totals and check final fees, margin limits and related renewal effects. |
| `Service`, `Migrations`, `Scan` and `Store` | Register the native cron hook, manage schema versions, resume scans and retain snapshots, authorisation and audit evidence. |
| `Decisions` | Revalidate the latest complete run and actual TLD under lock. Apply or revert eligible prices using a shared transaction and exact read-back. |
| `Dashboard`, `Api/Admin` and `Controller/Admin` | Render the native administration interface and enforce the current staff session, permissions and CSRF checks. |

## Design constraints

Use the configured account and its test mode. API origins are restricted to official Openprovider endpoints to prevent a request from forwarding credentials to a user-supplied host. Currency, active TLDs, prices and tax settings come from the installation and the account response. Rule defaults are editable. Synthetic test data stays out of the installer.

The existing daily pricing mechanism must be off for the selected registrar. A manual refresh only proposes changes. The pricing job never creates a domain, changes a registrar assignment, activates a TLD, edits an agreement or rewrites a stored invoice.

Provider cooldowns apply to the registrar account and environment across configuration revisions. Cap each delay at one hour from the failed run, including deadlines saved by older versions. Test that short delays survive settings changes and that expired delays stay inactive.

## Qualification

Run the [isolated tests](tests/README.md) and compare the [compatibility boundaries](COMPATIBILITY.md) on every targeted release. Verify the downloaded installer on a fresh release copy, compare original core hashes after uninstall and rebuild both archives from clean source. Confirm provider behaviour using an approved sandbox account. The [release checklist](RELEASE-CHECKLIST.md) separates packaging checks from live-site acceptance.
