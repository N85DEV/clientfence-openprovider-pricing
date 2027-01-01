# Changelog

## Unreleased

- Cap provider retry delays at one hour. Apply the cap to existing deadlines from the original failure time and preserve valid cooldowns across settings changes.

## 0.1.1

- Identify N85 DEV as the module author and link to the project.
- Expose ClientFence’s native Settings entry, opening the existing configuration dialog only for staff with the existing configure and TLD-management authority.
- Add the native manage_settings permission for navigation; it does not bypass configure, approval or automation controls. No pricing calculations, registrar calls or price-write paths changed. Upgrading retains the existing safe reauthorisation behaviour.

## 0.1.0

- Added a standalone ClientFence staff module, native migration steps, fine-grained permissions, scheduled hook, encrypted account selection, dashboard and calculator.
- Added a restricted account pricing reader for Openprovider REST v1, with separate environment selection, catalogue paging, retry limits, token recovery, provider back-off and timestamped snapshots.
- Added exact net margin and markup calculations, fee rounding, profit bounds, FX and tax checks, operation-specific overrides and multi-year reconciliation.
- Added TLD opt-in by record ID, assignment and price lock checks, review thresholds, controlled bulk approval, audit receipts and guarded rollback. Rebinding or changing base currency clears enrolments. Reactivation and upgrade disarm automatic application.
- Added isolated native installation and impact tests, synthetic fixtures, a read-only sandbox probe and a verified distribution builder. No ClientFence core changes or new production libraries.
- Restricted installations with separate checkout enforcement to previews. See [compatibility and limitations](COMPATIBILITY.md).
