# Pricing baseline implementation (PRC / AT-04)

## Implementation status — 2026-12-02

Issue #4 is implemented as an additive Pricing domain for the Laravel modular monolith. The implementation includes effective-dated default and customer price lists, exact server calculations, line and document discounts, permitted charges, effective tax rates and exemptions, immutable posted snapshots, audit evidence, IAM enforcement, a management workspace, cashier quotes, and receipt breakdowns.

The exact external AT-04 and BR-01–BR-18 text is not stored in this repository. Staging sign-off must copy and execute that authoritative material; automated coverage cannot by itself mark those external scenarios passed.

## Diagram and boundary decisions

The pinned PRC diagrams define `PriceList`, `PriceEntry`, `TaxRate`, invoice lines, discount allocations, and the flow resolve → discount → tax/rounding → snapshot. In this codebase:

- Catalogue owns item and variant identity. Pricing references `item_variants.id`.
- Pricing owns sale-price resolution and tax configuration. Catalogue's original sale-price columns remain compatibility fields, not the posting authority.
- Sales/POS owns document posting. The setup-sale acceptance flow calls Pricing and references an immutable `pricing_calculations` snapshot.
- Parties owns verified, effective-dated customer price-list assignments. Quotes and sale posting derive eligible list IDs on the server from the selected active customer.
- Returns can consume stored line allocations and tax facts without recalculating them from current configuration.

## Calculation contract

All money is integer minor units. Quantity and percentages use fixed scales. `ExactMath` performs overflow-safe multiplication/division and half-up rounding without PHP floating point.

1. Resolve the highest-priority eligible customer price, then the default retail price.
2. Apply an authorized price override.
3. Extend quantity × unit price.
4. Apply line discounts.
5. Allocate document discount with largest remainder and stable line-position tie-breaking.
6. Apply permitted line/document charges.
7. Calculate line tax or record an exemption. Exclusive tax is added; inclusive tax is extracted.
8. Sum lines and round the document payable to the configured increment.
9. Recalculate during posting and preserve an immutable versioned snapshot.

Effective periods are inclusive and cannot overlap for the same list/variant or tax profile. Posted snapshots retain resolved list, original and overridden prices, basis, applied rate, exemption, adjustment allocations, tax, rounding and totals.

## Requirement traceability

| Requirement | Implementation | Verification |
| --- | --- | --- |
| FR-PRC-01 | `price_lists`, `price_entries`, `PriceResolver`, explicit priorities and effective periods | default/customer/future/priority/overlap feature tests |
| FR-PRC-02 | amount/percentage discounts, IAM and approval integration, non-negative guard | calculator and HTTP negative tests |
| FR-PRC-03 | overflow-safe largest-remainder allocation saved per calculation line | exact-math and snapshot tests |
| FR-PRC-04 | versioned `tax_rates`, exemptions, inclusive/exclusive calculation and snapshot fields | inclusive/exclusive/exemption feature tests |
| FR-PRC-05 | `PricingCalculator`, permitted charges, document rounding, server quote, posted receipt breakdown | quote, setup-sale, receipt and regression tests |
| FR-PRC-06 | pricing/config audit events, override evidence and immutable calculations | audit and post-mutation snapshot tests |

## Security and validation

- Pricing routes use the existing authenticated, active, tracked-session middleware.
- Management, overrides, discounts, charges and exemptions have separate permissions.
- Customer-list eligibility is derived from effective assignments maintained in Parties; browser-supplied eligibility IDs are ignored.
- The posting action ignores browser totals, recalculates under the posting transaction and persists only the server result.
- Configuration records are deactivated/versioned; posted calculation rows are never updated.

## Acceptance execution

Run `scripts/test-at04.ps1` against the isolated test database. Before issue closure, record staging URL/version, deployed commit, database version, test data, expected and actual results, tester and date. Attach the JUnit report and manually execute the authoritative AT-04 and applicable BR-01–BR-18 scenarios.
