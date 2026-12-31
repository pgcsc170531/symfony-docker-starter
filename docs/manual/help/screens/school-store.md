---
title: School Store & POS
route: app_tenant_product, app_tenant_store, app_tenant_api_product_details
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR, ROLE_STORE
summary: Products in stock, selling at the POS to a pupil or a walk-in customer, and the store ledger.
---

# School Store & POS

The store sells physical items — books, uniforms, stationery — and keeps its own ledger, separate from school fees.

## Products

Open **Store → Products**.

- **Add** a single item: name, category, price, stock, and optionally the class it is for.
- **Bulk import CSV** takes `Name | Category | Price | Stock | Class`. In the Class column use the base level only (`JSS 1`, never `JSS 1A`).
- Low or out-of-stock items can be topped up by editing the product.

## Selling at the POS

Open **Store → POS**.

**To an enrolled pupil** — search the pupil by name or admission number, add items to the cart, and choose:
- **Paid now** — record the payment (cash/POS/transfer) and print a receipt.
- **Add to bill** — the sale becomes a store invoice the parent can see and pay from the portal.

**Walk-in sale** — press **Walk-in sale**, type a customer name (e.g. "Mr Ibrahim"), add items, and take payment immediately. A cash receipt is generated to print.

## The store ledger

Open **Store → Sales** (or **Finance → Invoices → Store**).

- Every POS sale is listed, separated into walk-in and enrolled-pupil sales.
- Unpaid store bills can be chased the same way as fees — they appear in the debtors report when store purchases are included.
- Store income appears separately in the income stream and income statement.

> Stock is reduced when the sale completes, not when the cart is opened. A held cart is not a sale.
