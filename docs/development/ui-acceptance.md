# UI Compatibility, Accessibility & Decimal Acceptance (`#21`, `AT-04`, `AT-22`)

## 1. Decimal & Calculation Verification (`NFR-22`, `AT-04`, `AT-24`)
- Fixed-point integer minor units (`Money`) and `ExactMath` (quantity scale `1,000,000`, half-up rounding, largest-remainder allocation) are verified by:
  - `tests/Unit/Pricing/ExactMathTest.php`
  - `tests/Feature/Pricing/PricingTest.php`
  - `tests/Feature/Acceptance/ValuationAcceptanceTest.php::test_rs_13_3_numerical_scenario`
  - `tests/Feature/Acceptance/NumericalScenarioAcceptanceTest.php`

## 2. Keyboard, Focus & Non-Color State (`NFR-15`)
- **Counter POS (`resources/js/pos/PosApp.tsx`):** Full keyboard shortcuts, labelled inputs, visible `focus-visible` outlines, readable inline validation errors, and text/icon state indicators (not color-only).
- **Management views (`resources/views/`):** Shared `layouts/app.blade.php` navigation with `aria-current="page"`, `focus-visible` links, `<x-form-errors />`, and `<x-status-badge>` text labels alongside color.

## 3. Responsive Viewports & Windows Browsers (`NFR-16`, `NFR-17`, `AT-22`)
- **POS minimum resolution:** `1366x768` desktop layout (with collapsible sidebar).
- **Management views minimum width:** `768px` (`/` overview, `/reports`, `/data`, `/sales`, `/inventory`, `/valuation`) using responsive Tailwind grids and `app-table-wrap` horizontal scroll wrappers.
- **Staging browser sign-off checklist (record exact versions on staging):**
  - [ ] Windows Chrome (current major): version `___`, tester `___`, date `___`
  - [ ] Windows Chrome (previous major): version `___`, tester `___`, date `___`
  - [ ] Windows Edge (current major): version `___`, tester `___`, date `___`
  - [ ] Windows Edge (previous major): version `___`, tester `___`, date `___`
