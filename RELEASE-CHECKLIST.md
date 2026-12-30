# Release checklist

Use this checklist for each candidate. Technical evidence is separate from approval to deploy, enable Automatic or publish.

## Package qualification

- [ ] Record the module version, upstream archive digests, PHP extensions, database version and exact ClientFence product version.
- [ ] Read the current official module, registrar, cron and Openprovider API documentation. Inspect the installed adapter and any custom checkout and renewal services.
- [ ] Lint every PHP file, run the unit and staff DOM tests, and check both archives against the reviewed allowlist in `bin/package.php`.
- [ ] Confirm only `modules/Oppricing/` is in the installation archive. Verify `SHA256SUMS`. Check both archives for private data, endpoints outside the provider allowlist, credentials, logs, editor output and stray files.
- [ ] Run `tests/native.sh` for each supported release. Require native activation and migrations, one listener, default Review, empty enrolments, preview only, role controls, rollback, upgrade, removal and unchanged core hashes.
- [ ] Compare active cart, standard renewal, negotiated override, stored quote and issued invoice evidence. Check that ordinary term totals use the correct first-year and renewal fields.
- [ ] Verify concurrency, reruns, stale input, back-off, expired token, incomplete catalogue, promotion, premium, nonstandard renewal and disabled operation tests.
- [ ] Run the [sandbox probe](tests/README.md) with an approved test account and only synthetic labels. Reconcile account costs, currencies and terms. Keep only sanitised counts.
- [ ] Review [current evidence and limits](runbook.md). Verify that a clean build reproduces both release assets and that each documented download works without a signed-in session.

## Site-specific checks still required before a live rollout

- [ ] Obtain site-owner approval for any deployment or live change. Public availability of a package gives no authority to modify an installation.
- [ ] Restore a non-production clone, mask customer data and confirm the host's transaction, custom checkout and settlement paths. Do not bypass a preview-only guard.
- [ ] Test a real staff browser at the installation's admin prefix, with the site's CSP, locale and theme. Verify restricted-role controls and that the client area cannot retrieve wholesale details.
- [ ] Verify actual staff alert delivery to an authorised private test inbox, including a failed provider lookup. Confirm the configured default currency, timestamp source, VAT treatment, fixed processing basis, caps and fee model.
- [ ] Verify the existing native scheduler is off for the selected account and the normal ClientFence cron is healthy. Observe one full daily interval on a private test site. Confirm that manual and concurrent runs do not publish.
- [ ] Archive the before-state, restore plan, evidence and approved change limits. Perform a Review-only preview for the target catalogue after authorisation. Resolve stale rates, missing terms, unsupported contexts, fixed-price offers and special agreements.
- [ ] Obtain explicit approval for live catalogue changes. Only the responsible staff member should authorise Automatic after reviewing customer effects. Recheck the first run, native retail read-back, skipped rows, notification path and rollback preview.
- [ ] Verify the installed version and retain the original checksums and rollback evidence.
