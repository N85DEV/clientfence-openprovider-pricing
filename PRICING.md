# Pricing examples and calculation contract

## Net margin

Let \(C\) be the verified wholesale cost in the retail currency, \(F\) the fixed processing and payment costs, \(r\) the proportional payment fee and \(m\) the larger of target and minimum margin. Rates in formulas are fractions. With tax excluded and a single operation, the raw minimum is

\[
P_m = \frac{C + F}{1 - r - m}.
\]

For minimum absolute profit \(A\), also require

\[
P_A = \frac{C + F + A}{1 - r}.
\]

Take the larger value and round **up** to the selected field increment. Round the gateway charge using its own convention, recompute profit, and advance another increment if necessary. The module checks both monetary and percentage caps on the resulting price. If eligible minima, the selected increment and a maximum cannot coexist, the row is held for review. The engine never resolves the conflict by undercutting a floor.

The default method uses a true sale-price margin. In **Markup on wholesale** mode, the target sets an additional minimum profit of \(C \times \text{markup}\) after costs. A separate minimum margin still applies. A markup of 10% on 10.00 with no other costs yields 11.00 and a 9.09% margin.

## Worked case

For a £10.00 wholesale price, 4% fee, £1.50 processing cost, zero fixed gateway fee, 10% target and £0.50 increment,

\[
P_m = \frac{10 + 1.50}{1 - 0.04 - 0.10} = 13.372093\ldots
\]

The selling price is **£13.50**. The payment fee is **£0.54** and net profit is **£1.46**, an actual margin of **10.81%**. A cap of £1.45 blocks this result. A cap of 10.81% also blocks it because the actual fraction is slightly higher than its displayed value.

| Variation on that case | Pre-tax price | Payment | Net profit | Margin |
| --- | ---: | ---: | ---: | ---: |
| Minimum profit £2.50 | £15.00 | £0.60 | £2.90 | 19.33% |
| VAT 20%, fee on gross | £13.50 | £0.65 | £1.35 | 10.00% |
| Foreign cost 12.50, 1.25 foreign units per pound, 2% buffer | £14.00 | £0.56 | £1.74 | 12.43% |

In the VAT row, the buyer pays £16.20 and the £2.70 collected tax is excluded from revenue. The gross-fee calculation uses that rounded payment amount. A tax-exempt sale is checked separately against the caps. No customer fee, tax setting or invoice is changed.

## Currency, fees and terms

- FX uses the ClientFence convention of foreign units per one base unit. Divide foreign cost by the rate and multiply by one plus the buffer. In the example, the protected cost is £10.20. Same-currency calculations ignore the buffer. The stored rate and update time must still match when applying.
- Given two domains, three operations and one payment with £1.50 processing, the processing charge is £3.00 per-domain basis, £4.50 per-operation basis or £1.50 per-transaction basis. A £0.30 fixed payment fee is counted once in all three cases. In **Calculator**, enter the sum of wholesale costs across the transaction and both counts.
- The saved catalogue models one operation for one domain in one payment. It does not observe a future basket or add a fee at checkout. Multiple separately priced items can recover more fixed cost than a single grouped payment incurs. Check the grouped simulation and stay in Review if an exact basket-level cap or allocation is required. No supported hook was identified for guaranteed basket-level repricing across carts, renewal invoices and external storefronts.
- If a two-year registration quote is 22.00 and a verified annual renewal costs 12.00, the first-year cost is 10.00. With the worked-case fee rules the two-year sale is 27.50. If the existing annual retail renewal is 15.00, the registration field is 12.50. ClientFence adds the later renewal year, recovering processing only once in the model. A three-year quote must also reconcile and meet its limits.
- For renewals the module verifies annual and minimum-period quotes, other offered years and enrolled existing names. A ten-year order renews for nine years under the native term cap. A nine-year renewal below the registry minimum is held. For a registration it checks the minimum total and later-year decomposition. It checks the effects of a changed renewal field on multi-year registrations. Non-linear costs, missing years, ambiguous transfers or inconsistent currencies require review. Temporary promotions and premium flags never become ordinary automatic prices.

The engine uses BCMath with numeric strings. It retains the conversion denominator in comparisons, rounds fees in minor units and only rounds displayed margins at the end. A conservative upper limit on the search and the supported field size prevents unbounded calculation. A failed calculation never supplies a substitute zero cost.
