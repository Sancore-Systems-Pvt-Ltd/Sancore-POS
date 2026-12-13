# Interface and decimal acceptance (#21)

## Code review evidence

`PosApp.tsx` defines F2 item search, F4 customer search, F8 or Ctrl+Enter completion and F9 hold. Search lists support arrow keys, Enter and Escape. Main controls have labels; status messages use text and `role="status"` or `role="alert"`. `resources/css/app.css` defines visible `focus-visible` outlines, and the shared status badge includes text alongside color. The numerical acceptance suite covers monetary and quantity boundaries.

## Manual acceptance record

The following checks need a running staging build and real Windows browsers. Record tester, date, operating system, exact browser version, viewport, scenario, expected and actual result, and screenshots for failures. No browser or viewport result is claimed from the static review.

On 13 December 2026 this workstation had Chrome `159.0.8154.59` and Edge `159.0.4402.55` installed. Their versions were read from the executable metadata; neither browser was used for an authenticated acceptance run. Previous major versions were not found in the standard installation paths.

| Check | Required result | Current evidence |
| --- | --- | --- |
| POS keyboard only | Search, customer, cart, tender, hold and complete usable with visible focus and readable errors | Static code review; manual run pending |
| POS 1366 × 768 | No lost core action or horizontal overflow | Pending browser run |
| Management 768 px | `/`, `/reports`, `/data`, `/sales`, `/inventory`, `/valuation` usable | Pending browser run |
| Chrome and Edge | Current and previous major versions on Windows pass | Exact versions and run pending |
| Decimal boundaries | Tax, quantity, currency, discount and allocation match documented integer results | Automated numerical suite; final AT-22 record pending |
