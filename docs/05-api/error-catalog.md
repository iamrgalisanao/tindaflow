# Error Catalog — TindaFlow POS API (Stage 4)

## Status
DRAFT — Stage 4. Every code below corresponds to a real frozen Stage 2/3
rule or an obvious protocol requirement — none is speculative. Envelope
shape and HTTP status mapping are defined once here and used identically
across [openapi.yaml](openapi.yaml).

**Governance note (2026-09-18, store-setup pass)**: the five rows dated
2026-09-18 were added as a plain forward commit past `stage-6c-baseline`,
not via the reconstruct-and-re-tag procedure used for every earlier
addition to this file. All five are motivated by wholly new operations
(`InvoiceSeries`/`InventoryLocation`/`fiscalInstallationAssignTerminal`)
that had no draft in this document at any prior stage — unlike every
previous addition, none of them complete a gap in already-frozen content,
so no existing `stage-*-baseline` tag needed to move. This is an explicit
owner decision (see `docs/PROJECT-MANIFEST.md`'s store-setup section) to
extend forward-commit governance to this file for genuinely-new surface,
while completing a gap in an *already-frozen* response (as `TERMINAL_NOT_
FOUND`/`NO_CURRENT_SHIFT` did) still requires the full reconstruction
discipline.

**Governance exception (2026-09-19, users pass)**: `USER_NOT_FOUND` was
likewise added as a plain forward commit, but — unlike the store-setup
codes — it *does* complete a gap in already-frozen responses
(`userGet`/`userUpdate`/`userDeactivate`'s `404`s), so the strict rule
above calls for reconstruction. The owner explicitly chose to forward-
commit it instead, mainly because the repository is now published and a
reconstruction would mean force-pushing `main` and the baseline tags. This
is a recorded, one-time exception, not a new default: the next code that
fills a gap in an already-frozen response reopens the question. No
`stage-*-baseline` tag moved.

**Governance note (2026-09-20, stage 25)**: the four `STOCK_COUNT_*` /
`STOCK_TRANSFER_NOT_FOUND` rows were added as a plain forward commit under
the store-setup rule above: every one belongs to a wholly new operation
(stock counts and transfers, no prior draft at any stage), so none completes
a gap in an already-frozen response and no reconstruction question arises.
No `stage-*-baseline` tag moved.

**Governance note (2026-11-27, tax setup refusals)**:
`TAX_REGISTRATION_UNRESOLVED` and `TAX_CLASSIFICATION_MISMATCH` complete a
gap in an already-frozen response (`saleFinalize`'s `409`), the case the
2026-09-19 note says reopens the governance question. Both refusals already
existed and answered an uncoded `500`. The owner approved the fix after being
told it needs new API error codes; they are a plain forward commit, because
reconstructing a baseline would still mean force-pushing the published `main`
and tags. No `stage-*-baseline` tag moved.

## Standard error envelope

```json
{
  "error": {
    "code": "FISCAL_DAY_CLOSED",
    "message": "The current fiscal day is already closed.",
    "details": {},
    "request_id": "b3f1a2c4-..."
  }
}
```

`code` is stable and machine-readable (never changes meaning across
versions once shipped). `message` is human-readable and may change wording
freely. `details` is an optional object for field-level or contextual
data (e.g., which field failed validation). `request_id` always matches
the `X-Request-ID` the response carried, even on success — see
[api-design.md](api-design.md) §Request correlation.

## HTTP status semantics

| Status | Meaning | Used for |
|---|---|---|
| 400 | Malformed request / protocol error | Unparseable JSON, missing required header where the header itself (not its value) is absent |
| 401 | Authentication required | No/invalid session |
| 403 | Authenticated but capability denied, or terminal not authorized | Missing capability; unenrolled/revoked terminal on a terminal-scoped operation |
| 404 | Resource does not exist | Unknown ID, or a resource whose existence is itself conditional (e.g. "no open shift") |
| 409 | Current-resource-state conflict, concurrency conflict, or idempotency-key reuse with a different payload | Business-state conflicts (already voided, fiscal day closed) and the `IDEMPOTENCY_KEY_REUSED` case |
| 422 | Structurally valid request containing invalid field/domain input | Failed validation on well-formed input (e.g. negative quantity, missing reason) |
| 429 | Rate limit | Login brute-force throttling, checkout-endpoint rate cap |
| 500 | Unexpected server fault | Anything not otherwise classified |
| 503 | Required local service unavailable | Database unreachable at the moment of request, where the application can meaningfully detect and report this rather than hanging |

200-with-an-error-flag is never used — every failure is a non-2xx status
with the envelope above.

## Domain error codes

| Code | HTTP | Meaning | Frozen source |
|---|---|---|---|
| `AUTHENTICATION_REQUIRED` | 401 | No valid session | — (protocol) |
| `AUTHORIZATION_DENIED` | 403 | Authenticated, but lacks the required capability | Stage 2 invariant #52, capability catalog §2.2 |
| `TERMINAL_NOT_ENROLLED` | 403 | This browser has no terminal credential | ADR-011 |
| `TERMINAL_REVOKED` | 403 | This browser's terminal credential was revoked | ADR-011 |
| `SHIFT_REQUIRED` | 409 | Operation requires an open shift; none exists at this terminal | Stage 2 invariant #29/#35 |
| `SHIFT_ALREADY_OPEN` | 409 | This cashier or this terminal already has an open shift | Stage 2 invariants #33/#34 |
| `SHIFT_NOT_OPEN` | 409 | Referenced shift is not open (e.g. cash movement against a closed shift) | Stage 2 §2.5 |
| `SHIFT_ALREADY_CLOSED` | 409 | Attempted to close an already-closed shift | Stage 2 §2.5 state machine |
| `FISCAL_DAY_NOT_OPEN` | 409 | Operation requires an open fiscal day; none exists | Stage 2 invariant #35 |
| `FISCAL_DAY_CLOSED` | 409 | The relevant fiscal day has already closed | Stage 2 invariants #2 (void eligibility)/#69; BIR-014 |
| `FISCAL_DAY_HAS_OPEN_SHIFT` | 409 | Cannot close a fiscal day while any shift referencing it is open | Stage 2 invariant #36 |
| `SHIFT_NOT_FOUND` | 404 | Referenced shift does not exist, or exists only for a different terminal than the credential presented — indistinguishable from "does not exist," matching how every other terminal-scoped resource never confirms cross-terminal existence | Shift-close module implementation discovery — `shiftClose`/`shiftCashMovementCreate`/`shiftXReadingCreate`/`shiftXReadingList`'s `404` `NotFound` responses already referenced the generic `Error` envelope with no code registered; follows the same resource-specific-404 pattern already established by `TERMINAL_NOT_FOUND`/`PRODUCT_NOT_FOUND`/etc. |
| `FISCAL_DAY_NOT_FOUND` | 404 | Referenced fiscal day does not exist, exists only for a different terminal than the credential presented, or (for `fiscalDayZReadingGet`) exists but has not closed yet and so has no Z-Reading — one deliberately non-enumerating outcome for `fiscalDayZReadingGet`'s two distinct "not found" causes, matching the project's existing non-enumeration convention (e.g. `ENROLLMENT_TOKEN_INVALID`) | Shift-close module implementation discovery — `fiscalDayClose`/`fiscalDayZReadingGet`'s `404` `NotFound` responses already referenced the generic `Error` envelope with no code registered |
| `PRODUCT_NOT_FOUND` | 404 | Referenced product does not exist | — |
| `MENU_GROUP_NOT_FOUND` | 404 | Referenced menu group does not exist, or exists only in a different store than the authenticated actor's own — indistinguishable from "does not exist" | ADR-016 slice 1.1 (2026-10-25) — follows the resource-specific-404 pattern of `PRODUCT_NOT_FOUND`/`TERMINAL_NOT_FOUND` |
| `DISH_CATEGORY_NOT_FOUND` | 404 | Referenced dish category does not exist, or exists only in a different store than the authenticated actor's own — indistinguishable from "does not exist" | ADR-016 slice 1.2 (2026-10-25) — resource-specific-404 pattern of `MENU_GROUP_NOT_FOUND` |
| `DISH_NOT_FOUND` | 404 | Referenced dish does not exist, or exists only in a different store | ADR-016 slice 1.2 (2026-10-25) |
| `MEAL_NOT_FOUND` | 404 | Referenced meal does not exist, or exists only in a different store | ADR-016 slice 1.2 (2026-10-25) |
| `MEAL_OPTION_GROUP_NOT_FOUND` | 404 | Referenced meal option group does not exist, or belongs to a meal of a different store | ADR-016 slice 1.2 (2026-10-25) |
| `MEAL_OPTION_NOT_FOUND` | 404 | Referenced meal option does not exist, or belongs to a meal of a different store | ADR-016 slice 1.2 (2026-10-25) |
| `PRODUCT_INACTIVE` | 422 | Referenced product is deactivated and cannot be sold. Also returned for a meal's hidden backing product named as a plain `product_id` (those products are sold only through `items[].meal`) | Module C; extended by ADR-016 slice 1.3 |
| `MEAL_NOT_AVAILABLE` | 409 | A meal line cannot be sold right now: the meal does not exist in this store, or it, its menu group, an option group, a chosen option, dish or dish category is hidden, or no price is in force for the choice. Nothing was recorded; the till re-reads `GET /menu` and the cashier chooses again. `details` names the meal and the option/dish/category | ADR-016 slice 1.3 (2026-10-25) |
| `MEAL_SELECTION_INVALID` | 422 | A meal line's selection does not satisfy the meal's configuration (MENU-003): a group's pick count outside `min_select..max_select`, an option that is not the meal's or not offered under the group it was sent with, an option picked twice, or a quantity other than 1. `details` carries the group and the counts where they apply | ADR-016 slice 1.3 (2026-10-25) |
| `BARCODE_NOT_FOUND` | 404 | No product matches the scanned barcode | Module D |
| `TAX_REGISTRATION_UNRESOLVED` | 409 | `saleFinalize`: the store has no tax registration in effect on the sale date, or more than one, and the status is never guessed. In `SLIP` mode no registration is a normal state (the sale is computed as non-VAT) and only more than one is refused. `details` carries `reason` (`NONE` or `OVERLAPPING`) and `date`. Nothing is written | Stage 2 invariant #54; `tax_registrations` migration comment |
| `TAX_CLASSIFICATION_MISMATCH` | 409 | `saleFinalize`: a line's tax class does not fit the store's registration (a VAT-registered store sells only `VATABLE`/`VAT_EXEMPT`/`ZERO_RATED` lines, a non-VAT store only `NON_VAT`). The line is never reclassified and the whole sale is refused; nothing is written. Meal and add-on lines take their class from the registration on the sale date (ADR-016, amended 2026-11-29), so only a product's own line can be refused. `details` carries `product_id`, `product_name` (the name the line would be sold under), `tax_classification` and `tax_registration_type` | invariants.md TAX-NV-002/003 (rules 74, 75) |
| `INSUFFICIENT_PAYMENT` | 422 | Sum of payments is less than the server-computed grand total | Stage 2 invariant #8 |
| `INVALID_PAYMENT_TOTAL` | 422 | Payment total is structurally invalid (e.g. negative, zero with no credit-sale support) | Stage 2 §2.7 (no credit sales in V1) |
| `IDEMPOTENCY_KEY_REQUIRED` | 400 | Header omitted on an operation that requires it | ADR-010 |
| `IDEMPOTENCY_KEY_REUSED` | 409 | Same `(terminal, key)` presented with a different request hash | ADR-010 |
| `SALE_NOT_FOUND` | 404 | Referenced sale does not exist | — |
| `SALE_NOT_VOIDABLE` | 409 | Void eligibility conditions not met — used both at request time (`saleVoid`) and, re-checked, at execution time (`voidApprove`); at execution time this leaves the void `REQUESTED`, never auto-`REJECTED` (Stage 2 amendment pass 4) | Stage 2 §2.8 five/six-condition eligibility |
| `SALE_ALREADY_VOIDED` | 409 | A concurrent or prior void already succeeded for this sale | Stage 2 invariant #21, partial unique index |
| `VOID_NOT_FOUND` | 404 | Referenced void does not exist | — (added pass 3, `GET /voids/{voidId}`) |
| `VOID_NOT_PENDING_APPROVAL` | 409 | `POST /voids/{voidId}/approve` or `/reject` called against a void that is no longer `REQUESTED` | Stage 2 state-machines.md §2 (added pass 3) |
| `REFUND_NOT_ALLOWED` | 409 | Sale is voided (invariant #29), or otherwise not a valid refund target | Stage 2 invariants #25/#29 |
| `REFUND_EXCEEDS_REMAINING_QUANTITY` | 422 | Requested refund quantity exceeds what remains for that `sale_item` | Stage 2 invariant #27 |
| `REFUND_EXCEEDS_REMAINING_AMOUNT` | 422 | Requested refund amount exceeds `net_line_amount` less prior refunds | Stage 2 invariant #28/DISC-004 |
| `REFUND_SETTLEMENT_MISMATCH` | 422 | `SUM(settlements.amount)` does not equal the derived refund total | Stage 2 invariant #70 |
| `REFUND_NOT_FOUND` | 404 | Referenced refund does not exist | — (added pass 3, `GET /refunds/{refundId}`) |
| `REFUND_NOT_PENDING_APPROVAL` | 409 | `POST /refunds/{refundId}/approve` or `/reject` called against a refund that is no longer `REQUESTED` | Stage 2 state-machines.md §3 (added pass 3) |
| `INVOICE_NOT_FOUND` | 404 | Referenced invoice does not exist | — |
| `EMPLOYEE_NOT_FOUND` | 404 | `employeeLookup`: no employee of the cashier's store has this code (the match is exact; case and surrounding whitespace are ignored). Also the admin operations: the employee does not exist or belongs to another store — indistinguishable. `details` carries `employee_code` or `employee_id` | ADR-016 slice 3.1 (2026-10-25) — `employeeLookup` and the Employee operations, new |
| `EMPLOYEE_INACTIVE` | 409 | `employeeLookup`, `employeeCreditStatusGet` and `saleFinalize` with a CREDIT payment: the code is real but the employee is deactivated, so they cannot be charged. Distinct from `EMPLOYEE_NOT_FOUND` so the cashier is told to ask an administrator rather than re-scan | ADR-016 slice 3.1 (2026-10-25) |
| `CREDIT_LIMIT_EXCEEDED` | 409 | `saleFinalize` with a CREDIT payment: the sale would take the employee past their credit limit (by employee type, `credit_policies`) for the cut-off period of the sale — `used` (CHARGE minus REVERSAL of that period) plus this sale is more than the limit. Exactly meeting the limit is allowed; one centavo over is refused. `details` carries `employee_code`, `limit`, `used`, `remaining`, `requested`, `period_start`, `period_end` so the till can show them. Raised under the employee row lock, so two tills cannot both pass. There is no override yet (slice 3.3 adds the supervisor override); the same key may be retried after the cart changes | ADR-016 slice 3.2 (2026-10-26), invariants.md CREDIT-003 |
| `CREDIT_MIXED_TENDER` | 422 | `saleFinalize`: a CREDIT payment appears together with any other payment (cash, GCash, a second CREDIT row ...). Credit must be the sale's only payment | ADR-016 slice 3.2, CREDIT-001 |
| `CREDIT_EMPLOYEE_REQUIRED` | 422 | `saleFinalize`: a CREDIT payment without `employee_id`, or an `employee_id` on a sale with no CREDIT payment. (A malformed `employee_id` is `VALIDATION_FAILED`; an unknown or other-store employee is `EMPLOYEE_NOT_FOUND` 404; a deactivated one is `EMPLOYEE_INACTIVE` 409) | ADR-016 slice 3.2, CREDIT-001 |
| `CREDIT_REFUND_SETTLEMENT_INVALID` | 422 | `saleRefund` / `refundApprove`: a sale paid with credit must be refunded with `CREDIT` settlements only (no cash leaves the drawer), and a sale that was not paid with credit cannot be refunded with a `CREDIT` settlement | ADR-016 slice 3.2, CREDIT-002 |
| `CREDIT_OVERRIDE_INVALID` | 422 | `creditOverrideGrant`: the code did not work. ONE answer for a wrong code, an approver that does not exist or is in another store, an inactive one, one without a code and one without `CREDIT_LIMIT_OVERRIDE`, so the response never reveals which approvers exist or hold a code (the audit log records the real reason). Also `saleFinalize` with a `credit_override_token` that matches no grant. `details` is empty. Only a wrong code counts toward the lockout | ADR-016 section 6, invariants.md OVR-002 (slice 3.3) |
| `CREDIT_OVERRIDE_LOCKED` | 423 | `creditOverrideGrant`: five wrong codes locked this approver's override for 15 minutes; the right code is refused too until the lock ends (an administrator clearing the code, or the approver setting a new one with their password, also ends it). `details.retry_after_minutes` | ADR-016 section 6, OVR-002 (slice 3.3) |
| `CREDIT_OVERRIDE_EXPIRED` | 409 | `saleFinalize` with a `credit_override_token`: the approval is past its 5 minutes or was already used by a sale. Nothing was charged; the cashier asks a manager again | ADR-016 section 6, OVR-001 (slice 3.3) |
| `CREDIT_OVERRIDE_NOT_ALLOWED` | 403 | `creditOverrideGrant`: the approver is the cashier themselves. `saleFinalize` with a `credit_override_token`: the approval belongs to another terminal, employee or cashier, is for less than this sale's total, or its approver is no longer active or no longer holds `CREDIT_LIMIT_OVERRIDE`. The message says which in words; nothing was charged | ADR-016 section 6, OVR-001 (slice 3.3) |
| `INSUFFICIENT_STOCK` | 409 | `saleFinalize`, only when the store has switched `block_sale_without_stock` ON: the sale demands more of a tracked product than is on hand (the demands of one product are totalled across the cart; a product with no stock record counts as zero; a negative balance is short too). The WHOLE sale is refused and nothing is written (no sale, invoice or slip number, payment, credit entry, stock movement or idempotency result), so the same `Idempotency-Key` may be sent again once stock is entered. `details.shortfalls[]` lists EVERY short line `{kind: PRODUCT, product_id, name, mode: RUNNING (or DAILY for a plain daily product), stock_date, required, available}`; since slice B a short dish is `{kind: DISH, product_id (its hidden pool), dish_id, name, mode: DAILY, stock_date, required, available}` in portions, the demand of the whole cart (meals, a Combo side, ala carte) added up per dish and `details.override_available` says whether a manager may approve this sale. Not transient: the till never retries it by itself (unlike `CONCURRENCY_CONFLICT`) | ADR-017 section 6, STK-001 (slice A) |
| `STOCK_OVERRIDE_INVALID` | 422 | `stockOverrideGrant`: the code did not work. ONE answer for a wrong code, an approver that does not exist or is in another store, an inactive one, one without a code and one without `STOCK_SALE_OVERRIDE`. `saleFinalize` with a `stock_override_token` that matches no approval | ADR-017 section 9, STK-005 (slice A); mirrors `CREDIT_OVERRIDE_INVALID` |
| `STOCK_OVERRIDE_LOCKED` | 423 | `stockOverrideGrant`: five wrong codes (counted together with wrong codes typed for the credit override) locked this approver for 15 minutes. `details.retry_after_minutes` | ADR-017 section 9 (slice A); mirrors `CREDIT_OVERRIDE_LOCKED` |
| `STOCK_OVERRIDE_EXPIRED` | 409 | `saleFinalize` with a `stock_override_token`: the approval is past its 5 minutes or was already used by a sale. Nothing was sold; the cashier asks a manager again | ADR-017 section 9 (slice A); mirrors `CREDIT_OVERRIDE_EXPIRED` |
| `STOCK_OVERRIDE_NOT_ALLOWED` | 403 | `stockOverrideGrant`: the approver is the cashier, nothing in the cart is short, or the store switched overrides off. `saleFinalize` with a `stock_override_token`: the approval belongs to another terminal or cashier, was given for a different cart (the shortfall changed), its approver can no longer approve, or overrides are switched off | ADR-017 section 9 (slice A); mirrors `CREDIT_OVERRIDE_NOT_ALLOWED` |
| `DAILY_STOCK_BELOW_SOLD` | 422 | `dailyStockEntryCreate`: a line would lower an item's cooked total for the day below what is already sold (the remaining would go negative). NOTHING from the entry is written. `details.items[]` `{kind, id, name, cooked_now, requested, sold}` | ADR-017 section 8, STK-004 (slice B) |
| `STOCK_MODE_CHANGE_BLOCKED` | 409 | `productUpdate` (stock_mode / track_inventory) or `dishUpdate` (stock_mode): a product or dish cannot change between running and daily stock, or stop counting stock, while it still holds some (the running balance, or today's remaining), or while an active ala carte item draws from the dish. `details.position`. The manager adjusts it down to zero first | ADR-017 section 3 (slice B) |
| `STOCK_ENTRY_APPROVAL_REQUIRED` | 403 | `dailyStockEntryCreate` by a user without STOCK_ADJUST (a cashier) and no `stock_entry_token`. Nothing is written | ADR-017 slice B, client decision 5, STK-007 |
| `STOCK_ENTRY_APPROVAL_INVALID` | 422 | `dailyStockApprovalCreate`: the code did not work. ONE answer for a wrong code, an approver that does not exist or is in another store, an inactive one, one without a code and one without STOCK_ADJUST. `dailyStockEntryCreate` with a `stock_entry_token` that matches no approval | ADR-017 slice B, STK-007; mirrors `STOCK_OVERRIDE_INVALID` |
| `STOCK_ENTRY_APPROVAL_LOCKED` | 423 | `dailyStockApprovalCreate`: five wrong codes (counted together with the credit and stock override codes) locked this approver for 15 minutes. `details.retry_after_minutes` | ADR-017 slice B; mirrors `STOCK_OVERRIDE_LOCKED` |
| `STOCK_ENTRY_APPROVAL_EXPIRED` | 409 | `dailyStockEntryCreate` with a `stock_entry_token`: the approval is past its 5 minutes or was already used. Nothing is saved; the cashier asks a manager again | ADR-017 slice B; mirrors `STOCK_OVERRIDE_EXPIRED` |
| `STOCK_ENTRY_APPROVAL_NOT_ALLOWED` | 403 | `dailyStockApprovalCreate`: the approver is the cashier. `dailyStockEntryCreate`: the approval belongs to another terminal, cashier or stock day, or its approver can no longer approve | ADR-017 slice B; mirrors `STOCK_OVERRIDE_NOT_ALLOWED` |
| `BILLING_RUN_NOT_FOUND` | 404 | `billingRunGet`: the saved billing run does not exist, or belongs to another store — indistinguishable | ADR-016 section 8 (slice 4.1); follows `SLIP_NOT_FOUND` |
| `BILLING_RECONCILIATION_FAILED` | 500 | `billingStatementGet` / `billingRunCreate`: the statement built from the sale snapshots does not equal the credit ledger's CHARGE minus REVERSAL for the same sales (or an adjustment's lines do not add up to its ledger entry). Nothing is shown or saved; `details` carries the figures. A defect to investigate, not a user mistake | ADR-016 section 8 / invariants.md BILL-001 (slice 4.1) |
| `CHEQUE_NOT_FOUND` | 404 | `billingChequeGet` / `billingChequeReturn`: the cheque does not exist, or belongs to another store — indistinguishable | ADR-016 section 8 (slice 4.2); follows `BILLING_RUN_NOT_FOUND` |
| `CHEQUE_DUPLICATE` | 409 | `billingChequeRecord`: a cheque with the same bank (case-insensitive) and number is already recorded and not returned (entered twice, or a double click). `details.existing_cheque_id`. A returned cheque does not count, so a re-presented cheque can be recorded again | ADR-016 slice 4.2 amendment |
| `CHEQUE_ALLOCATION_EXCEEDS_OWED` | 409 | `billingChequeRecord`: an allocation is more than its cut-off period currently owes (billed minus the cheques already received), including a period with no charges or already paid in full. `details`: `period_start`, `period_end`, `owed`, `requested`. Nothing is recorded; the figures can change between viewing and saving, so the screen reloads them | invariants.md BILL-002 (slice 4.2) |
| `CHEQUE_ALREADY_RETURNED` | 409 | `billingChequeReturn`: the cheque is already RETURNED (RETURNED is final; a cheque paid later is recorded as a new cheque). `details.returned_on` | invariants.md BILL-007 (slice 4.2) |
| `WRITE_OFF_EXCEEDS_OWED` | 409 | `billingWriteOffRecord`: the amount is more than the cut-off period currently owes (billed - received - net written off), including a period that owes nothing (no charges, paid, already written off, overpaid). `details`: `period_start`, `period_end`, `owed`, `requested`. Nothing is written; the figures can change between viewing and saving, so the screen reloads them | invariants.md BILL-008 (slice 4.3) |
| `WRITE_OFF_CHEQUE_INVALID` | 409 | `billingWriteOffRecord`: the linked cheque does not exist in this store (`details.problem` = `not_found`), is not RETURNED (`not_returned`) or did not pay that period (`wrong_period`) | ADR-016 slice 4.3 amendment |
| `WRITE_OFF_REQUEST_REUSED` | 409 | `billingWriteOffRecord`: the same `request_id` was used with different content than the write-off it created. `details.write_off_id`. (The same id with the same content is not an error: it returns the original with 200) | ADR-016 slice 4.3 amendment |
| `WRITE_OFF_NOT_FOUND` | 404 | `billingWriteOffReverse`: the write-off does not exist, or belongs to another store — indistinguishable | follows `CHEQUE_NOT_FOUND` |
| `WRITE_OFF_ALREADY_REVERSED` | 409 | `billingWriteOffReverse`: the write-off was already reversed (a reversal is final; write the amount off again as a new write-off). `details.reversal_id` | invariants.md BILL-009 (slice 4.3) |
| `WRITE_OFF_NOT_REVERSIBLE` | 409 | `billingWriteOffReverse`: the id is itself a REVERSAL row; a reversal cannot be reversed | invariants.md BILL-009 (slice 4.3) |
| `SLIP_NOT_FOUND` | 404 | Referenced slip (the document of a sale made in SLIP mode) does not exist, or belongs to another store — indistinguishable | ADR-016 slice 2.2a — `saleSlipGet`/`saleSlipReprint`, new operations; follows `INVOICE_NOT_FOUND` |
| `SALE_DOCUMENT_MODE_CHANGE_BLOCKED` | 409 | `PUT /sale-document-settings/mode`: a shift or business day is open on some terminal of the store, so the way sales are documented cannot change. `details` carries `open_shifts` and `open_fiscal_days`; close every shift and day, then retry. A missing capability is the generic `FORBIDDEN` (403) | ADR-016 section 7 / invariants.md SLIP-001 — `saleDocumentModeSet`, a new operation |
| `INVOICE_SERIES_EXHAUSTED` | 409 | `invoice_series.ending_number` reached; finalization cannot allocate a number | Stage 2 invariant #19 |
| `STOCK_ADJUSTMENT_REASON_REQUIRED` | 422 | Adjustment/damage/expired movement submitted with an empty reason | Stage 2 invariant #46 |
| `CONCURRENCY_CONFLICT` | 409 | A generic current-state race lost against another request (used only where no more specific code above applies) | architecture.md §24 |
| `RATE_LIMITED` | 429 | Request throttled (e.g. login brute-force throttling, checkout-endpoint rate cap); emitted directly by throttling middleware, not a domain exception | module-a-auth-terminal-initialization.md §14 Ruling 6; `openapi.yaml`'s `TooManyRequests` response |
| `VALIDATION_FAILED` | 422 | Request body failed structural/shape validation at the `FormRequest` boundary (a required field missing, or malformed — e.g. not a valid email) — distinct from a domain-specific 422 (`PRODUCT_INACTIVE`, `INSUFFICIENT_PAYMENT`, etc.), which is raised by business logic against otherwise well-formed input. `details` carries the field → message(s) map. Applies uniformly to every operation's `UnprocessableEntity` response; no operation has bespoke structural-validation semantics (verified across every `422` in `openapi.yaml`) | Module A A1 correction — every `authLogin`/etc. `422` already referenced this same envelope with no code registered for the generic case |
| `ENROLLMENT_TOKEN_INVALID` | 409 | `POST /terminal/enroll`'s enrollment token does not exist, has already been used, has expired, or belongs to a different store than the authenticated actor — one deliberately non-enumerating outcome for every way a one-time enrollment token can be unusable, matching the project's existing non-enumeration convention (e.g. `AUTHENTICATION_REQUIRED` never distinguishing unknown-email from wrong-password) rather than inventing a separate code per sub-case | Module A A3 discovery — `openapi.yaml`'s `terminalEnroll` `409` ("Token already used, expired, or revoked") already referenced the generic `Error` envelope with no code registered; `CONCURRENCY_CONFLICT` was checked and rejected as a reuse candidate (its own description is race-specific, and the contract describes one outcome, not three to split across codes) |
| `TERMINAL_NOT_FOUND` | 404 | Referenced terminal does not exist, or exists only in a different store than the authenticated actor's own — indistinguishable from "does not exist," matching how every other store-scoped resource never confirms cross-store existence | Module A A3 final closeout discovery — `terminalGet`/`terminalCreateEnrollmentToken`/`terminalRevoke`'s `404` `NotFound` responses already referenced the generic `Error` envelope with no code registered; follows the same resource-specific-404 pattern already established by `PRODUCT_NOT_FOUND`/`SALE_NOT_FOUND`/`VOID_NOT_FOUND`/`REFUND_NOT_FOUND`/`INVOICE_NOT_FOUND` — no generic/reusable "not found" code exists in this catalog to reuse instead |
| `TERMINAL_LIMIT_REACHED` | 409 | The installation's signed license allows no more active tills: `POST /terminals`, the console `tindaflow:create-terminal`, or issuing an enrollment token for a **revoked** terminal (re-enrolling takes a seat back). `details` carries `max_terminals` and `in_use`; `max_terminals` 0 means no till can be added at all: the ADR-014 license is missing, forged, expired or issued for another installation, or, in a shop licensed by activation (ADR-019 slice 4), its license is NOT_ACTIVATED, EXPIRED or LOCKED (the message names the state). Never raised for a till that is already enrolled and selling | ADR-014 (2026-10-03) — `terminalCreate`, a new operation; follows `INVOICE_SERIES_ALREADY_ACTIVE` as a 409 business-state conflict |
| `LICENSE_NOT_ACTIVE` | 409 | The installation's activation (ADR-018) does not allow this. `shiftOpen`: refused unless the license state is ACTIVE or WARNING. `saleFinalize`: refused only when the open shift is more than 18 hours old on trusted time and the state is EXPIRED, LOCKED or NOT_ACTIVATED. `details.reason` is one of `NOT_ACTIVATED`, `EXPIRED`, `CLOCK_ROLLBACK`, `FINGERPRINT_MISMATCH`, `REVOKED`, `CHAIN_INVALID`, `SHIFT_TOO_LONG` and `details.state` the license state. Raised only when the certificate enforces: a build with no vendor key (LEGACY) and a certificate in `report` mode refuse nothing. Never raised for `shiftClose`, reports, reprints, voids, refunds or exports, nor for a replay of a request that already completed. Not transient: the till does not retry it | ADR-018 decision 2 — `shiftOpen` and `saleFinalize` gain this 409; follows `TERMINAL_LIMIT_REACHED` as a licensing refusal |
| `LICENSE_CODE_REFUSED` | 422 | `licenseCodeApply` (ADR-018 decisions 3 and 6): an offline code was not applied. The message says why in words: mistyped, signed by a key this build does not accept, made for another installation or certificate number, already used (or a newer one used), would not make the license run longer, its period already over, two extensions in a row already used, the installation locked or revoked, or this computer's clock more than an hour behind. Nothing changes and the code is not used up | ADR-018 slice 9 (Manager area) |
| `PAIRING_REQUEST_INVALID` | 409 | A till pairing request (ADR-015) cannot be used: it does not exist, belongs to someone else, the secret is wrong, it has expired, was declined, was already used, or had five wrong codes entered — one deliberately non-enumerating outcome, following `ENROLLMENT_TOKEN_INVALID` | ADR-015 (2026-10-23) — `terminalPairingRequestClaim`/`Approve`/`Reject`, new operations |
| `PAIRING_REQUEST_LIMIT` | 429 | Too many till requests are already waiting for approval in the store (20); `details.limit` carries the number | ADR-015 (2026-10-23) — `terminalPairingRequestCreate`; the per-person rate limit is the generic `RATE_LIMITED` |
| `NO_CURRENT_SHIFT` | 404 | `GET /shifts/current`: no shift is currently open for this terminal — a resource whose existence is itself conditional, per this document's own HTTP-status-semantics table (§"no open shift" example) | `shiftOpen`/`shiftCurrentGet` implementation discovery — `openapi.yaml`'s `shiftCurrentGet` `404` response is descriptively labeled "SHIFT_NOT_OPEN," but that name is already a distinct, frozen 409 code for a different scenario (a shift referenced by ID, found closed — e.g. a cash movement against a closed shift); reusing it here would violate this document's own "a given code's HTTP status never changes" rule. `SHIFT_REQUIRED` (409, closest semantic match) is equally frozen at a different status. No existing code fits a 404 "no shift is currently open" outcome |
| `FISCAL_INSTALLATION_NOT_FOUND` | 404 | Referenced fiscal installation does not exist, or exists only in a different store than the authenticated actor's own | Store-setup pass (2026-09-18) — motivated entirely by the new `fiscalInstallationAssignTerminal` operation, which has no prior frozen draft; follows the same resource-specific-404 pattern already established by `TERMINAL_NOT_FOUND`/`PRODUCT_NOT_FOUND`/etc. |
| `INVOICE_SERIES_NOT_FOUND` | 404 | Referenced invoice series does not exist, or exists only in a different store than the authenticated actor's own | Store-setup pass (2026-09-18) — `invoiceSeriesClose`, a wholly new operation with no prior frozen draft |
| `INVOICE_SERIES_ALREADY_ACTIVE` | 409 | `invoice_series_one_active_per_installation` already has an ACTIVE row for this fiscal installation; the existing one must be closed (`invoiceSeriesClose`) before a new one can be activated — deliberately not an implicit auto-supersede, since silently retiring a fiscally-significant numbering sequence is not this API's decision to make | Store-setup pass (2026-09-18) — `invoiceSeriesCreate`, a wholly new operation with no prior frozen draft |
| `INVOICE_SERIES_ALREADY_CLOSED` | 409 | `invoiceSeriesClose` called against a series that is already CLOSED | Store-setup pass (2026-09-18) — mirrors the existing `SHIFT_ALREADY_CLOSED` shape exactly; wholly new operation with no prior frozen draft |
| `INVENTORY_LOCATION_NOT_FOUND` | 404 | Referenced inventory location does not exist, or exists only in a different store than the authenticated actor's own | Store-setup pass (2026-09-18) — `inventoryLocationUpdate`, a wholly new operation with no prior frozen draft |
| `USER_NOT_FOUND` | 404 | Referenced user does not exist, or exists only in a different store than the authenticated actor's own | Users pass (2026-09-19) — the `404` of the new `userActivate` operation and of the already-frozen `userGet`/`userUpdate`/`userDeactivate`, whose `NotFound` responses had no code registered. **Forward-committed by explicit owner decision** (see the governance note above) rather than reconstructed |
| `STOCK_COUNT_NOT_FOUND` | 404 | Referenced stock count does not exist, or exists only in a different store than the authenticated actor's own | Stage 25 (2026-09-20) — the `404` of the ten new stock count and transfer operations; follows the resource-specific-404 pattern of `USER_NOT_FOUND`/`TERMINAL_NOT_FOUND` |
| `STOCK_COUNT_NOT_OPEN` | 409 | A count that is already `POSTED` or `CANCELLED` was edited, posted or cancelled. `details.status` says which | Stage 25 — mirrors `SHIFT_ALREADY_CLOSED`/`INVOICE_SERIES_ALREADY_CLOSED`; one code for both final states because the caller's remedy is the same (start a new count) |
| `STOCK_COUNT_ALREADY_OPEN` | 409 | The location already has a count in progress (at most one `OPEN` count per location: two open counts of the same shelf would each post a correction against the same stock). `details.stock_count_id` is the open count, so a second counter can join it | Stage 25 — mirrors `INVOICE_SERIES_ALREADY_ACTIVE`; backed by a partial unique index, not just a check |
| `STOCK_TRANSFER_NOT_FOUND` | 404 | Referenced stock transfer does not exist, or exists only in a different store than the authenticated actor's own | Stage 25 — `stockTransferGet` |

No further codes are defined speculatively. A new code is added only when
implementation surfaces a real, distinct failure mode this list doesn't
already cover — not pre-emptively.

## Error code → HTTP status is a stable contract

Once shipped, a given `code`'s HTTP status never changes (e.g.
`FISCAL_DAY_CLOSED` is always `409`, never reassigned to `422`) — clients
may safely branch on `code` without re-deriving behavior from the status
alone.
