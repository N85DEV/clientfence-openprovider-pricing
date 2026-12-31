# Staff configuration and approvals

## Authority

Grant native module access and `oppricing.view` to every staff member who needs to see private costs. ClientFence's super-administrator rules still apply. All data requests require an active signed-in staff identity matching the session, a POST and a valid session CSRF token. The page uses the native API URL and CSRF mechanism and sends a matching `X-CSRF-TOKEN` header. Client and guest APIs are absent.

| Permission | Capability | Additional requirement |
| --- | --- | --- |
| `view` | Read the dashboard, price history and simulated results | Keep to staff authorised to see reseller costs |
| `export` | Export filtered private results | `view` |
| `sync` | Start or resume a manual read | `view` and `servicedomain.manage_tlds` |
| `manage_settings` | Open the native Extensions Settings entry | Native module access; separate configure permission still needed to edit |
| `configure` | Select a registrar, save rules and stop scheduling | `view` and `servicedomain.manage_tlds` |
| `automate` | Enable unattended application | `configure`, `view`, `servicedomain.manage_tlds` and explicit impact confirmation |
| `approve` | Approve eligible rows, including change-threshold exceptions | `view` and `servicedomain.manage_tlds` |
| `rollback` | Preview and perform a safe reversal | `view` and `servicedomain.manage_tlds` |

A job can only publish under an active authorising staff member who still has the required automation permissions. Protect admin access, the database, backups and CSV files as commercial data.

## Registrar, environment and schedule

Use **Configuration** to choose an existing registrar by its name, ID and test mode. Sandbox and production use separate ClientFence records and pinned provider origins. One account is active at a time. Saving a different account, environment, encrypted configuration or default currency clears enrolments and starts a new history scope. Check every global monetary amount. Past audit evidence remains in the database and cannot be applied across scopes.

| Mode | Scheduled behaviour | Manual behaviour |
| --- | --- | --- |
| Off | Skips the job | A bound account permits a read-only preview. Approvals and rollback are blocked. |
| Review (default) | Collects and evaluates once daily | Sync, inspect, approve or preview a rollback with the appropriate permissions |
| Automatic | Only cron may apply eligible pending rows | Sync remains a preview. Staff may approve threshold exceptions separately. |

A fresh installation is unbound. Save the account in Review, check the preview, then enrol individual operations. Automatic requires the separate acknowledgement shown before saving. Every saved settings revision invalidates the previous proposals and cancels unfinished work for that revision. Changing TLD rules while Automatic is active returns the whole module to Review. Reactivation and upgrade also clear automatic authority. Manual sync cannot restart a running scheduled job.

## Inputs

Use decimal strings with a period and no currency symbols or separators. Monetary rules are in the default currency. Amounts use two decimal places. Wholesale costs and rates support up to eight decimal places, percentages up to four. Negative values, exponents, unknown options, zero increments, contradictory bounds and infeasible fee and margin combinations are rejected.

| Field | Default | Meaning |
| --- | --- | --- |
| Method and target | True net margin, 10% | Minimum retained share of net sale proceeds. Markup instead sets a profit floor as a percentage of buffered wholesale cost. |
| Payment fee | 0% | Proportional gateway charge |
| Fixed payment | 0.00 | Once for the modelled transaction |
| Fixed processing and basis | 0.00 per operation | Count once per domain, operation or transaction. A multi-year registration is one operation. |
| Fee base | Amount including VAT | Select amount excluding VAT only if the provider actually uses this basis. |
| Fee rounding | Nearest, half up | Optionally round the proportional fee up to a minor unit. |
| Minimum and maximum net profit | Empty | Absolute amount for the offered term |
| Minimum and maximum profit margin | Empty | Compare exact profit to net sale revenue before display rounding |
| Price increment | 0.01 | Positive multiple of a minor unit, such as 0.10, 0.50 or 1.00 |
| FX buffer | 0% | Applied only when converting a foreign wholesale amount |
| Review changes over | 20% | Absolute percentage increase or decrease against the original field price. Equality is allowed. A zero baseline requires approval. |

Set fees explicitly before enrolling anything. The extension cannot infer the customer's eventual payment method. Use the highest applicable fee and validate both low-fee and high-fee outcomes if caps matter. Use Review where a single fee model is insufficient. [Pricing examples](PRICING.md) show the calculation and limitations.

## TLD rules

Select an assigned extension. Tick the exact operations to enrol. Enrolment belongs to the current native record ID. Recreating the same extension requires a new selection. Unselected operations stay locked. Set shared overrides under **All operations** or save an individual registration, renewal or transfer override. The most specific entry wins. A blank override inherits the next broader rule. Type `none` in an optional minimum or maximum field to remove an inherited bound. Save each override before changing the selector.

**Pause**, **Lock prices** and **Exclude** all prevent updates without modifying the native row. Exclusion omits operation-specific quote requests. The account-wide catalogue may still contain a cost. ClientFence's own price lock, assignment, inactive state and disallowed actions are also enforced. Enrolling renewals permits read-only price checks of matching existing domain names with the selected registrar. Do not enrol customer names against a sandbox account.

## Read and act on results

- Search by ASCII or punycode TLD and filter by operation or status. The default view covers existing assigned TLDs. **New extensions** shows unassigned catalogue entries absent from the installation. They have no approval path. Use ClientFence's own separately authorised process to add one, then opt in and rescan.
- Retail is the current native field. Proposed is the suggested field. The change compares the original preview price to its proposal, even after a later edit. Fees and profit describe the first offered term. The TLD link opens the full term calculations, costs, actor and timestamp. Expand a decision for its per-term table and any registration totals affected by a renewal rate. Expand **Calculation evidence** for the underlying figures. **Price history** also works when there is no current preview.
- **Pending** is eligible for review. **Unchanged** needs no write. **Applied** and **Rolled back** record completed decisions. **Locked** is ineligible. **Failed** means a required input was unavailable or invalid. **Review required** covers unresolved risks or a change beyond the threshold. Only the threshold case, including a zero baseline, may be explicitly approved without new evidence.
- Select rows individually or use the page checkbox. **Review selected** lists the proposed changes and impact. **Apply these prices** is the write action. Each batch is transactional. A conflicting selection or concurrent edit aborts the batch. Refresh and inspect again.
- **Export CSV** exports all pages for the current filters with the original and current price, cost currency, observation time as Unix seconds, rate, profit and available status fields. Keep this file in restricted storage.
- Use **Price history > Preview rollback** on an applied event. Review each resulting term and its current below-cost risk. A reversal breaching costs, floors, caps or the current increment cannot be confirmed. A new preview is required after edits or a change in evidence. Pause the TLD after a successful reversal to keep a later scheduled run from restoring the suggestion.
