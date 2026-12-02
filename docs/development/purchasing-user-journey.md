# Purchasing and Receiving User Journey

## Page purpose

The **Purchasing and Receiving** page controls the process from ordering computer stock from a supplier until the stock is added to inventory.

The page supports:

- Purchase-order creation and issuing
- Supplier delivery receiving
- Partial and multiple receipts
- Sellable, quarantined, damaged, rejected and shortage classification
- Serialized item tracking
- Over-receipt approval
- Standalone receiving without a purchase order
- Inventory movement and provisional cost tracking
- Receipt reversal with safety checks

## Page sections

### Purchase orders

The top-left table lists purchase orders and their statuses:

- Draft
- Issued
- Partially received
- Received
- Cancelled

An empty table means no purchase order has been created yet.

### Goods receipts

The top-right table lists supplier deliveries that have been recorded.

A goods receipt records what physically arrived at the store. The received quantities may differ from the original order.

For example:

- Ordered: 10 laptops
- Delivered: 8 laptops
- Sellable: 7 laptops
- Damaged: 1 laptop

### Create purchase order draft

Use this section when the store wants to order stock.

Fields include:

- **Supplier** — the company being purchased from
- **Destination** — the branch or warehouse receiving the stock
- **Order date** — date the order was created
- **Expected date** — expected delivery date
- **Terms days** — supplier payment terms
- **Item** — product or SKU being ordered
- **Quantity** — number of units ordered
- **Unit rate** — purchase price per unit in minor currency units
- **Notes** — internal purchasing notes

The system calculates subtotal, tax and total using exact fixed-point arithmetic.

### Standalone receipt

Use this section when goods arrive without an existing purchase order.

A standalone receipt requires:

- Supplier
- Destination branch
- Reason
- Item
- Unit cost
- Sellable quantity

This is useful for urgent purchases or supplier deliveries that arrived before the formal purchase order was created.

## Computer store example

Assume the store is buying laptops from **ABC Computer Distributors**.

### Step 1: Create the purchase order

Enter:

- Supplier: ABC Computer Distributors
- Destination: Head branch
- Order date: 02/12/2026
- Expected date: 05/12/2026
- Item: Lenovo laptop SKU
- Quantity: 10
- Unit rate: `18000000` minor units

If LKR uses 100 minor units per rupee, `18000000` represents **LKR 180,000**.

The system saves a purchase-order draft.

### Step 2: Issue the order

After checking the details, the Purchasing Officer issues the order.

The system generates a number such as:

```text
PO-HEAD-000001
```

The order is now official and ready for receiving.

### Step 3: Receive the first delivery

The supplier delivers:

- 7 sellable laptops
- 1 damaged laptop
- 2 laptops still missing

Create a receipt with:

- Sellable quantity: `7`
- Damaged quantity: `1`
- Shortage quantity: `2`

When the receipt is posted:

- 7 laptops become available for sale.
- 1 laptop is recorded as damaged.
- 2 laptops remain outstanding on the purchase order.
- Inventory cost is recorded for the received stock.
- The order becomes **Partially Received**.

### Step 4: Receive the remaining laptops

When the supplier delivers the final 2 laptops, create another receipt:

- Sellable quantity: `2`

The purchase order becomes **Received** because the full ordered quantity has arrived.

## Important controls

- Rejected and shortage quantities do not increase sellable inventory.
- Damaged and quarantined items are tracked separately.
- Serialized products require unique serial numbers.
- Receiving more than ordered requires a reason and manager approval.
- Posting is protected against duplicate submissions.
- A posted receipt can only be reversed if the stock has not already been sold or consumed.
- Orders, receipts, stock movements and reversals are recorded for auditing.

## Current form behavior

The quick form starts with one item line for simplicity. The backend supports purchase orders with up to 200 lines.
