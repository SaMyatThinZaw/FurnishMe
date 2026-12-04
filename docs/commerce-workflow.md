# Commerce workflow and transaction contracts

## Request and session boundaries

Public PHP page controllers initialize configuration, request limits, the checked session and CSRF helpers before opening PDO. Logout uses session initialization alone. Role and ownership checks protect Administrator and customer routes. Form mutations require POST and the appropriate CSRF token. Bound parameters carry submitted values into SQL. Sessions hold cart state and retry context while MariaDB holds durable order and financial records.

## Cart and checkout

Signed Add tokens bind the product to a session request identity. Replaying the same Add uses its saved receipt. Quantity edits use cart revisions to detect stale submissions. JavaScript limits request waiting and retains the signed token or draft when the response is uncertain. The server reconciles cart state before the browser releases the Checkout guard. Forms have native fallbacks.

Checkout revalidates products, prices and stock on the server. The transaction locks product rows in ascending ID order, records the order and immutable item snapshots of name, SKU, price, quantity and total, and deducts stock. Money travels through integer cents in application calculations and exact decimal values in SQL. A customer-scoped checkout token identifies a committed order on retry. Session reconciliation clears only the cart tied to that checkout and preserves a newer revision.

## Fulfilment, payments and inventory

Fulfilment progresses independently of payment. The Administrator can cancel an eligible unpaid order and restore its reserved stock in the same transaction. Unavailable payment evidence blocks cancellation and delivery edits. Customer delivery edits require a Pending unpaid order, ownership and a matching version, with an identical-value retry supported. Reload the order when a write outcome is unconfirmed.

A COD confirmation records the full cash received once per order. A full refund records cash already paid out, preserves the original payment and appends a refund history record. Retry with the same refund operation ID after an uncertain result. Refunds leave stock and fulfilment independent. Staff handle received saleable inventory separately through manual adjustments. Automatic checkout/cancellation movement records are configurable. Stock deduction and restoration still occur with automatic logging disabled.

Payment/refund eligibility and cancellation serialize on the order lock. A failed or unconfirmed read stays unavailable. Printable order summaries, receipts and refunded receipts derive their content from the confirmed state and stored snapshots.

## Cash Activity, timestamps and uploads

Cash Activity reads order payments and refunds plus the existing Cashbook tracking header. History may contain earlier events. Period totals start at the approved Yangon tracking boundary. Fresh installs have no tracking header. The historical ledger is retained for compatibility and is outside the active Cash Activity workflow.

PDO preserves existing SQL modes and adds strict modes. The connection uses Yangon’s fixed `+06:30` offset for business-local datetime writes and presentation. Explicit UTC values such as `paid_out_at_utc` and the tracking boundary retain UTC semantics.

Product uploads use request and file limits, file type and signature checks, image decoding and generated paths. Cleanup of replaced images happens after confirmed writes and reference checks. When a database write is uncertain, retain potentially referenced images for reconciliation.
