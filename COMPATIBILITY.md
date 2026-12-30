# Compatibility, audit and integration boundaries

Check the actual ClientFence product version in `library/ClientFence/Version.php` and compare the installed adapter, price sync and checkout code. A framework version or a matching version label alone is insufficient.

## Compatibility matrix

| System | Evidence | Decision |
| --- | --- | --- |
| ClientFence 1.0.68, 1.0.71 and 1.0.72 upstream releases | Private clean release copies, released SQL seeds, PHP 8.4.29 and MariaDB 11.8.10. Staff API, Twig, lifecycle, dry run, synthetic writes and rollback checked. | Tested configurations subject to the guards below |
| Separate Openprovider retail enforcement | A custom checkout or settlement rule can supersede the TLD price. | The recognised retail enforcement class restricts the module to previews. Review any other customisations independently. |
| Other releases or customised builds | No evidence of exact compatibility | Retest against a disposable restore before use. The declared minimum is 1.0.68 and module API level is 1. |
| PHP and database | 64-bit PHP 8.3 minimum with BCMath, cURL and Intl. MySQL-compatible InnoDB, named locks, database metadata and shared DBAL/PDO connection required. | PHP 8.3 and Oracle MySQL require independent qualification. No SQLite support. |
| Currency and tax | Single store context, one base currency with two fractional digits, base rate one. Tax disabled or one unambiguous global exclusive-tax rule. | Variable taxes, tax-inclusive catalogue storage, site-specific pricing and other unsupported precision block writes. Gross-payment fees on an exclusive-tax catalogue are supported. |

## Official references

The [file layout](https://clientfence.com/docs/developers/file-structure/) and [module guide](https://clientfence.com/docs/developers/modules/) describe where custom modules, templates, services and controllers belong. Compare native [domain pricing features](https://clientfence.com/docs/hosting-and-domains/domains/), the [Servicedomain API](https://clientfence.com/docs/api-reference/servicedomain/) and the [cron guide](https://clientfence.com/docs/maintenance/cron/) with the installed source. Registrar API fields were checked against the [Openprovider developer portal](https://developer.openprovider.com/) and its [REST v1 explorer](https://developer.openprovider.com/rest-api-documentation.html). The upstream [ClientFence release archives](https://github.com/cPFence/clientfence/releases) are the integration-test baseline.

## Why the module uses these boundaries

1. `Servicedomain\Service::registrarGetConfiguration` decrypts the selected native record. No second password or saved bearer token is needed. The existing `Registrar_Adapter_Openprovider::getTldPrices` normalises prices using floating-point arithmetic and omits evidence needed to reconcile operation quotes and term-specific risks. Its authenticated transport is private. The module therefore implements only the missing read path, with no registrar transaction functions.
2. `Servicedomain\PriceSync::settings` and the underlying registrar mode must both say off. ClientFence already has markup, rounding, locking and daily sync. The native bulk apply operation can create or move TLDs and does not implement these margin and evidence rules. A native manual sync must not run concurrently. The module does not change the other scheduler's settings.
3. `Service::onAfterAdminCronRun` subscribes to the existing cron dispatcher. ClientFence's `ModuleMigrations` runs the manifest steps. Staff permissions, navigation, CSRF, email, API dispatch and Twig rendering use the host's existing services.
4. `Servicedomain\Service::tldUpdate` is the same supported service used by the native writer. Only one price string is supplied per call. A transaction, named lock and exact read-back protect the selected record. The module never writes a core price with SQL. It does use version-sensitive read models and row locks for fields the public API does not expose atomically.
5. A standalone extension cannot promise exact profitability after customer promotions, an external payment gateway, negotiated contracts or a second checkout price engine. It must never bypass the shop's settlement safeguards. The detected `Servicedomain\OpenproviderRetail` class forces preview-only operation. A different custom integration needs a separate review.

## Impact before enabling Automatic

| Customer situation | Expected result on the tested upstream path | Evidence |
| --- | --- | --- |
| New orders, active carts and unsaved estimates | A subsequent calculation can use the updated price. An already displayed amount may change on refresh. | `Product\Service::getCartProductViewData`, `Cart\Service::cartProductApiArray` and a reused synthetic cart item |
| Multi-year registration | First year uses the registration field. Later years use the renewal field. A renewal change can affect a registration total. | `Product\Service::getDomainRegistrationTotal` and term checks |
| Future existing-domain renewal | The next standard renewal uses the current renewal rate. ClientFence caps terms over nine years at renewal. | `Invoice\Service::domainRenewal`, `domainRenewalLine`, `Servicedomain\Service::capRenewalTerm` and a synthetic active order |
| Negotiated, free or discounted order | Existing order overrides, free renewal and promotion logic remain authoritative. Profit can differ from the catalogue estimate. | `Order\Service::domainRenewalPrice`, `Product\Service::hasFreeDomainRenewal` and a synthetic negotiated renewal |
| Saved quote and issued invoice | Existing amounts remain stored. No line, order, discount, contract, payment or invoice is rewritten. A downstream settlement check may still refuse a purchase. | `Invoice\Quotes`, issued invoice and quote rows compared before and after application, rollback and uninstall |
| Fixed currency and site prices | Exact overrides remain untouched. ClientFence can keep using those prices. No profitability guarantee applies to them. | `Product\CurrencyPrices` and the limited write payload |
| Premium names | The stock adapter checks premium availability and transfer eligibility. Renewal enrolment also checks existing name prices. | `Registrar_Adapter_Openprovider`, `Renewals` and held premium fixtures |

The staff interface presents this impact before Automatic and before batch approval. The assumptions above apply to native pricing paths. Custom storefronts can bypass those paths. The extension cannot perform live name-specific pricing at every checkout. Keep those paths disabled for automatic changes until verified.

## Wholesale and quote contract

| Request | Accepted evidence |
| --- | --- |
| `POST /v1/auth/login` | Short-lived bearer for the current PHP request only |
| `GET /v1/tlds` | Active rows with prices, stable total, ordered pages of up to 200, unique normalised names and matching row and price period limits |
| `GET /v1/domains/prices` | Explicit create, renew or transfer operation and period. Requires `price.reseller.currency` and `price.reseller.price` and explicit negative premium and promotion flags. |

The catalogue reads the `reseller` amount and currency of `prices.create_price`, `renew_price` and `transfer_price`. It never substitutes public product prices, a membership marketing tier or an anticipated discount. The account quote must substantiate the amount and currency. If a membership changes the actual quote, a mismatch is held. The read path checks promotion metadata, setup charges, enabled operations, ambiguous minima, nonlinear terms, free transfers and existing renewals. A random standard label is used for ordinary quotes. An enrolled renewal may send a matching existing label only to the same configured registrar environment. Only a digest, count and decision evidence are retained for existing names.

TLS peer and host verification are mandatory. Only the two official API origins selected by native test mode are permitted. Redirects are disabled. The transport limits response size and time, retries transient responses up to three attempts, renews an expired token once, and honours longer retry windows across workers. The only POST to the provider authenticates. No domain mutation endpoint exists in the module.

## Unresolved boundaries and upgrade-safe paths

- Where a separate pricing engine governs checkout or invoice settlement, changing a catalogue field cannot establish the final price. Keep the module in Review. Require an integration supported by the checkout provider and test the complete order, renewal and settlement path on a clone. The module never disables a separate checkout control.
- For exact basket fee allocation or name-level premium support, the host needs a documented, consistent quotation and finalisation contract across all purchase paths. Until then the calculator models grouped transactions separately. Never adjust customer invoices to reconcile catalogue estimates.
- A rate must be positive and its ClientFence row timestamp must be less than 24 hours old. This is local freshness evidence. Editing formatting or a manual rate can refresh a row without proving an upstream market timestamp. Accept this only with a verified currency update process. If that source cannot be trusted, leave foreign-cost TLDs unenrolled until an authoritative timestamped rate integration is available.
- A native registrar account may itself have broader authority. The extension cannot reduce an existing user's provider-side permissions. It requests no account changes and never exposes the decrypted password. Do not enable raw cURL traces, request dumps or verbose exception arguments on a deployed installation.
