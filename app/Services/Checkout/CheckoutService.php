<?php

namespace App\Services\Checkout;

use App\Domain\Exceptions\CreditLimitExceededException;
use App\Domain\Exceptions\CreditOverrideException;
use App\Domain\Exceptions\CreditTenderException;
use App\Domain\Exceptions\EmployeeInactiveException;
use App\Domain\Exceptions\EmployeeNotFoundException;
use App\Domain\Exceptions\FiscalDayNotOpenException;
use App\Domain\Exceptions\InsufficientPaymentException;
use App\Domain\Exceptions\InsufficientStockException;
use App\Domain\Exceptions\InvalidPaymentTotalException;
use App\Domain\Exceptions\ProductInactiveException;
use App\Domain\Exceptions\ProductNotFoundException;
use App\Domain\Exceptions\ShiftRequiredException;
use App\Domain\Exceptions\StockOverrideException;
use App\Domain\Exceptions\TaxClassificationMismatchException;
use App\Domain\Financial\FinancialCalculator;
use App\Domain\Financial\SaleLineInput;
use App\Domain\Financial\StatutoryDiscountCalculator;
use App\Domain\Money;
use App\Domain\Quantity;
use App\Enums\SaleDocumentMode;
use App\Models\AuditEvent;
use App\Models\ElectronicJournalEntry;
use App\Models\FiscalInstallation;
use App\Models\FiscalInstallationAccreditation;
use App\Models\FiscalInstallationPermitToUse;
use App\Models\Invoice;
use App\Models\MenuGroup;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemSelection;
use App\Models\SaleSlip;
use App\Models\Terminal;
use App\Models\User;
use App\Services\Credit\CreditLedger;
use App\Services\Employees\CreditPolicyService;
use App\Services\Employees\EmployeeAuditor;
use App\Services\Idempotency\CanonicalRequestHasher;
use App\Services\Idempotency\IdempotencyOperationType;
use App\Services\Idempotency\IdempotencyService;
use App\Services\Idempotency\OperationOutcome;
use App\Services\Inventory\StockAvailabilityService;
use App\Services\Inventory\StockDemandResolver;
use App\Services\Inventory\StockLedger;
use App\Services\Inventory\StockRules;
use App\Services\InvoiceNumbering\InvoiceSeriesAllocator;
use App\Services\Menu\MenuBackingProducts;
use App\Services\Menu\MenuGroupPath;
use App\Services\Menu\MenuPriceResolver;
use App\Services\Overrides\CreditOverrideService;
use App\Services\Overrides\OverrideAuditor;
use App\Services\Overrides\StockOverrideService;
use App\Services\Slips\SlipNumberAllocator;
use App\Services\Slips\SlipSnapshotBuilder;
use App\Support\GlobalLockOrder;
use App\Support\LockableResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ADR-003's checkout transaction script, made callable. Orchestrates
 * already-approved Stage 6A/6B components in the exact order ADR-003
 * specifies; this class introduces no new financial, concurrency, or
 * numbering rule of its own -- see docs/06-backend/stage-6c-sale-finalization.md
 * for the full evidence trail and the Stage 6C rulings this
 * implementation follows.
 *
 * Deliberately does not open its own `DB::transaction()`:
 * {@see IdempotencyService::execute()} already wraps its `$operation`
 * closure (this class's own orchestration) in one transaction, from the
 * reservation insert through to the reservation's completion update --
 * exactly the "same transaction" ADR-003/ADR-005 require. Every
 * `SELECT ... FOR UPDATE` lock taken inside {@see performCheckout()}
 * is released only when that outer transaction commits or rolls back.
 */
final class CheckoutService
{
    public function __construct(
        private readonly IdempotencyService $idempotencyService,
        private readonly CanonicalRequestHasher $requestHasher,
        private readonly FinancialCalculator $financialCalculator,
        private readonly FiscalInstallationResolver $fiscalInstallationResolver,
        private readonly InventoryLocationResolver $inventoryLocationResolver,
        private readonly TaxRegistrationResolver $taxRegistrationResolver,
        private readonly InvoiceSeriesAllocator $invoiceSeriesAllocator,
        private readonly StockLedger $stockLedger,
        private readonly StatutoryDiscountCalculator $statutoryDiscountCalculator = new StatutoryDiscountCalculator,
        private ?MealLineResolver $mealLineResolver = null,
        private ?SlipNumberAllocator $slipNumberAllocator = null,
        private ?SlipSnapshotBuilder $slipSnapshotBuilder = null,
        private ?CreditLedger $creditLedger = null,
        private ?CreditOverrideService $creditOverrides = null,
        private ?StockDemandResolver $stockDemands = null,
        private ?StockAvailabilityService $stockAvailability = null,
        private ?StockOverrideService $stockOverrides = null,
    ) {
        $this->mealLineResolver ??= new MealLineResolver(new MenuPriceResolver);
        $this->slipNumberAllocator ??= new SlipNumberAllocator;
        $this->slipSnapshotBuilder ??= new SlipSnapshotBuilder;
        $this->creditLedger ??= new CreditLedger(new CreditPolicyService(new EmployeeAuditor));
        $this->creditOverrides ??= new CreditOverrideService(new OverrideAuditor, $this->creditLedger);
        $this->stockDemands ??= new StockDemandResolver;
        $this->stockAvailability ??= new StockAvailabilityService($this->inventoryLocationResolver, $this->stockDemands);
        $this->stockOverrides ??= new StockOverrideService(new OverrideAuditor, null, $this->stockDemands, $this->stockAvailability);
    }

    /**
     * @param  array<string, mixed>  $payload  the already-shape-validated request body
     *                                         (openapi.yaml SaleFinalizeRequest) -- this
     *                                         class enforces domain/business invariants
     *                                         only, not request shape (stage-6c-sale-finalization.md
     *                                         "Gap 7" ruling).
     */
    public function finalize(string $terminalId, string $cashierId, string $idempotencyKey, array $payload): Sale
    {
        $requestHash = $this->requestHasher->hash($payload);

        try {
            $result = $this->idempotencyService->execute(
                $terminalId,
                $idempotencyKey,
                IdempotencyOperationType::Checkout,
                $requestHash,
                fn () => $this->performCheckout($terminalId, $cashierId, $idempotencyKey, $payload),
            );
        } catch (CreditOverrideException $refusal) {
            // The sale's transaction has rolled back (so the grant is still unused and nothing was charged). The refusal is audited NOW,
            // outside it, because an event written inside would have rolled back with it (ADR-016 section 6, CREDIT_OVERRIDE_REFUSED).
            $this->creditOverrides->recordCheckoutRefusal($refusal, Terminal::findOrFail($terminalId)->store_id, $cashierId, $terminalId);

            throw $refusal;
        } catch (EmployeeInactiveException|EmployeeNotFoundException $refusal) {
            // The employee ruled the sale out before any approval was looked at. A sale that brought one was still an attempt to use
            // it, so that is audited too (invariants.md OVR-001), outside the rolled-back transaction like the refusals above.
            if (is_string($payload['credit_override_token'] ?? null)) {
                $this->creditOverrides->recordCheckoutEmployeeRefusal(
                    $refusal->errorCode(), $payload['credit_override_token'], (string) $payload['employee_id'],
                    Terminal::findOrFail($terminalId)->store_id, $cashierId, $terminalId,
                );
            }

            throw $refusal;
        } catch (StockOverrideException $refusal) {
            // Same for a refused stock override (ADR-017 section 9, STOCK_OVERRIDE_REFUSED): the sale rolled back, the grant is unused.
            $this->stockOverrides->recordCheckoutRefusal($refusal, Terminal::findOrFail($terminalId)->store_id, $cashierId, $terminalId);

            throw $refusal;
        }

        return Sale::findOrFail($result->resultResourceId);
    }

    private function performCheckout(string $terminalId, string $cashierId, string $idempotencyKey, array $payload): OperationOutcome
    {
        $lockOrder = new GlobalLockOrder;
        $soldAt = Carbon::now();

        // ADR-016 section 5 / CREDIT-001: a credit sale is one CREDIT payment plus the employee it is charged to. Shape only, before any lock.
        $creditEmployeeId = $this->creditEmployeeId($payload);

        // ADR-003 step 2/3: resolve + lock the terminal's currently OPEN
        // shift, then fiscal day, in the frozen order. A single
        // `WHERE status = 'OPEN' ... FOR UPDATE` query is race-safe by
        // itself under PostgreSQL's READ COMMITTED isolation: FOR UPDATE
        // re-evaluates the WHERE clause against the latest committed row
        // version once the lock is granted, so a shift/fiscal_day closed
        // and committed by a concurrent transaction simply stops
        // matching -- no separate "resolve, then re-check" statement is
        // needed to satisfy ADR-003's "re-validate inside the lock".
        //
        // Module A decision register (docs/06-backend/module-a-auth-terminal-initialization.md,
        // Ruling 1): a Shift ties exactly one terminal_id and one
        // cashier_id together (invariants #33/#34), but only proves
        // "this cashier is operating this terminal" if BOTH are checked
        // -- filtering by terminal_id alone would happily use a shift
        // left open by a DIFFERENT cashier than the one this request
        // actually authenticated as (e.g. Cashier A left a shift open,
        // Cashier B is now logged into that terminal). The authenticated
        // $cashierId must match the shift's own cashier, not merely
        // share its terminal.
        $lockOrder->acquire(LockableResource::Shift);
        $shift = DB::table('shifts')
            ->where('terminal_id', $terminalId)
            ->where('cashier_id', $cashierId)
            ->where('status', 'OPEN')
            ->lockForUpdate()
            ->first();
        if ($shift === null) {
            throw ShiftRequiredException::forTerminalAndCashier($terminalId, $cashierId);
        }

        $lockOrder->acquire(LockableResource::FiscalDay);
        $fiscalDay = DB::table('fiscal_days')
            ->where('terminal_id', $terminalId)
            ->where('status', 'OPEN')
            ->lockForUpdate()
            ->first();
        if ($fiscalDay === null) {
            throw FiscalDayNotOpenException::forTerminal($terminalId);
        }

        $terminal = Terminal::findOrFail($terminalId);
        $storeId = $terminal->store_id;

        // Global Lock Order position 2 (after shift and fiscal day, before anything of the sale): the employee row, so two tills
        // charging one employee queue here and the second reads the balance the first left (CREDIT-003). Active and in this store, or refused.
        $creditEmployee = $creditEmployeeId === null ? null : $this->creditLedger->lockEmployeeForCharge($lockOrder, $storeId, $creditEmployeeId);
        $overrideGrant = null; // set below only when a supervisor approval is consumed to go past the limit
        $overrideLimit = [];

        // ADR-016 section 7: the store's document mode decides which of two paths this sale takes. INVOICE (every store until it
        // is switched) is the unchanged fiscal path below; SLIP skips the fiscal installation, the invoice series, the invoice row
        // and the journal entry and writes one sale_slips row instead. The mode cannot change while a shift is open
        // (SaleDocumentSettingsService), so it is stable for the whole life of the shift this checkout just locked.
        $documentMode = SaleDocumentMode::forStore($storeId);
        $slipMode = $documentMode->isSlip();

        // Stage 6C ruling, Gap 1: resolve the terminal's effective fiscal
        // installation at sold_at, [effective_from, effective_to).
        $fiscalInstallationId = $slipMode ? null : $this->fiscalInstallationResolver->resolveForTerminal($terminalId, $soldAt->toDateTimeString());

        // Stage 6C ruling, Gap 2: V1 always deducts from the store's
        // single default inventory location.
        $locationId = $this->inventoryLocationResolver->resolveDefaultForStore($storeId);

        // Stage 5 migration's own instruction: "no active row = finalization
        // must fail, a Stage 6 application check" (tax_registrations).
        //
        // SLIP mode prints no tax breakdown, and a canteen that issues its own invoices may never have registered a tax status:
        // with no registration on file the sale is computed as NON_VAT with every line NON_VAT (no VAT is invented), recorded in the
        // sale's own columns and in the audit event (open item 7, canteen-build-plan.md). A registration that does exist is used
        // exactly as in INVOICE mode.
        $taxRegistrationAssumed = false;
        if ($slipMode) {
            $registered = $this->taxRegistrationResolver->resolveForStoreIfAny($storeId, $soldAt->toDateString());
            $taxRegistrationAssumed = $registered === null;
            $taxRegistrationType = $registered ?? 'NON_VAT';
        } else {
            $taxRegistrationType = $this->taxRegistrationResolver->resolveForStore($storeId, $soldAt->toDateString());
        }

        // ADR-003 step 3 (continued): fetch each product's current snapshot.
        $items = array_values($payload['items']);
        $productIds = collect($items)->pluck('product_id')->filter()->unique()->values();
        // Scoped to the terminal's own store (domain-model.md SS2.1): a product from another store is
        // indistinguishable from one that does not exist, never sellable here.
        $products = Product::where('store_id', $storeId)->whereIn('id', $productIds)->get()->keyBy('id');
        foreach ($productIds as $productId) {
            if (! $products->has($productId)) {
                throw ProductNotFoundException::forId($productId);
            }
            // A meal's hidden backing product is inactive on purpose and is sold only through `items[].meal`; naming it
            // as a plain product is refused exactly like any inactive product (ADR-016 section 3).
            if (! $products[$productId]->active || $products[$productId]->menu_hidden) {
                throw ProductInactiveException::forId($productId);
            }
        }
        $groupPaths = $this->menuGroupPaths($products);

        // A plain item is one sale line at the product's own price. A meal item (ADR-016) is resolved by the server into the
        // meal line plus one line per add-on, priced from the menu at $soldAt; the client never sends a price for either.
        $specs = [];
        foreach ($items as $item) {
            if (isset($item['meal'])) {
                $resolved = $this->mealLineResolver->resolve($storeId, $item['meal'], (string) $item['quantity'], $soldAt);
                $mealLineNumber = count($specs) + 1;
                $specs[] = $this->mealSpec($resolved->meal, $item, $item['line_discount_amount'] ?? '0.00', null);
                foreach ($resolved->addOns as $addOn) {
                    $specs[] = $this->mealSpec($addOn, $item, '0.00', $mealLineNumber);
                }

                continue;
            }

            $product = $products[$item['product_id']];
            $specs[] = [
                'product' => $product,
                'quantity' => (string) $item['quantity'],
                'unit_price' => Money::fromApiString((string) $product->selling_price),
                'line_discount' => (string) ($item['line_discount_amount'] ?? '0.00'),
                'eligible' => (bool) ($item['order_discount_eligible'] ?? true),
                'meal' => null,
                'parent_line_number' => null,
                'name' => $product->name,
                'menu_group_path' => $groupPaths[$product->menu_group_id] ?? null,
            ];
        }

        // ADR-017 section 6 (slice A, a recorded exception to this frozen file). With the store's "block a sale without stock" setting OFF
        // (the default) none of this runs and the sale is exactly what it always was. With it ON, the sale's demand on tracked stock is
        // totalled per product across the cart (a missing stock record is zero) and checked here, cheaply and WITHOUT locks, before the
        // credit check and before the invoice-series or slip-counter lock is taken, so a hopeless cart fails fast and holds nothing. This
        // check is advisory: the decisive one runs at the stock step below, on locked rows. A cart that is short but carries a manager's
        // `stock_override_token` goes on; its grant row is locked NOW, at the OverrideGrant position of the Global Lock Order, so the stock
        // step needs no out-of-order lock.
        $stockRules = StockRules::forStore($storeId);
        // ADR-017 slice B: the sale's stock date (the store's stock day at the sale instant, after the cutover hour) and the stock lines of the cart.
        // A line is the stock row a sale line or chosen dish draws on: the product itself, or a dish's daily pool for an ala carte product linked
        // to a dish and for the dishes of a meal. With nothing daily in the cart these are exactly the sale's lines, as before.
        $stockDate = $stockRules->stockDateAt($soldAt);
        $stockLines = $this->stockDemands->linesFor($specs, $stockDate);
        $stockDemands = [];
        $stockOverrideToken = $payload['stock_override_token'] ?? null;
        $stockOverrideGrant = null;
        if ($stockRules->blockSaleWithoutStock) {
            $stockDemands = $this->stockDemands->demandsFrom($stockLines);
            $advisory = $this->stockDemands->shortfalls($stockDemands, $this->stockAvailability->availableForDemands($locationId, $stockDemands));
            if ($advisory !== [] && $stockOverrideToken === null) {
                throw InsufficientStockException::forShortfalls($advisory, $stockRules->overrideAvailable());
            }
            if ($stockOverrideToken !== null) {
                $lockOrder->acquire(LockableResource::OverrideGrant);
                $stockOverrideGrant = $this->stockOverrides->lockByToken($stockOverrideToken);
            }
        }

        // ADR-003 step 4: FinancialCalculator is the sole authority
        // (ADR-012) -- the client's own totals, if any, are never trusted.
        $lines = [];
        foreach ($specs as $index => $spec) {
            $lines[] = new SaleLineInput(
                lineNumber: $index + 1,
                quantity: new Quantity($spec['quantity']),
                unitPrice: $spec['unit_price'],
                lineDiscountAmount: Money::fromApiString($spec['line_discount']),
                orderDiscountEligible: $spec['eligible'],
                taxClassification: match (true) {
                    // A meal or add-on line (only these use a hidden product): it follows the store's registration on the sale
                    // date, not the class stored when the menu item was made (ADR-016, amended 2026-11-29).
                    $spec['product']->menu_hidden => MenuBackingProducts::taxClassUnder($taxRegistrationType),
                    $taxRegistrationAssumed => 'NON_VAT',
                    default => $spec['product']->tax_class,
                },
            );
        }

        $orderLevelDiscountAmount = Money::fromApiString((string) ($payload['order_level_discount_amount'] ?? '0.00'));
        $this->assertTheOrderDiscountHasALineToLandOn($lines, $orderLevelDiscountAmount, 'order_level_discount_amount');
        try {
            $calculation = $this->financialCalculator->calculateSale($lines, $orderLevelDiscountAmount, $taxRegistrationType);
        } catch (TaxClassificationMismatchException $mismatch) {
            // Sale line numbers are these specs' positions plus one. Say which item it is.
            $spec = $specs[$mismatch->lineNumber - 1];

            throw $mismatch->forItem($spec['product']->id, $spec['name']);
        }

        // A discount -- line or order-level -- may only be applied by a user holding DISCOUNT_OVERRIDE
        // (RoleCapabilityCatalog grants it to MANAGER/ADMIN only, never CASHIER; openapi.yaml's own
        // `override_reason` field description already says the capability check applies here). Mirrors
        // CashMovementService's Gate::forUser() pattern for CASH_OUT: the acting cashier must personally
        // hold the capability. There is no manager-PIN mechanism for discounts, and none to authorize
        // on someone else's behalf. The ONE scoped exception in the system is ADR-016 slice 3.3's supervisor
        // override of the CREDIT LIMIT (a named approver's code -> a single-use grant, consumed below); it
        // approves nothing else, least of all a discount. Checked against the server-computed total, never the client's raw
        // request fields, so a client cannot dodge the check by lying about which line produced it.
        //
        // Deliberately checked against THIS pass -- manual discounts only, before any statutory discount
        // below is added. A Senior Citizen/PWD discount is the customer's own legal entitlement (RA 9994/
        // RA 10754), not a discretionary override a cashier is granted, so it is computed after this gate
        // and never subject to it; see stage-36-statutory-discount.md's authorization design decision.
        if (! $calculation->discountTotal->isZero()) {
            Gate::forUser(User::findOrFail($cashierId))->authorize('DISCOUNT_OVERRIDE');
        }

        // Stage 36: RA 9994 (Senior Citizen) / RA 10754 (PWD) -- 20% off the VAT-exclusive price, VAT
        // exempt where the store charges VAT at all. Computed from the pass above's own already-governed
        // figures (taxableSales/vatAmount/vatExemptSales/zeroRatedSales/nonVatSales), never re-derived by
        // hand -- see StatutoryDiscountCalculator. FinancialCalculator (ADR-012's sole authority for this
        // arithmetic) is then called a second time, with the affected lines reclassified VAT_EXEMPT and
        // the computed amount folded into the order-level discount, so the existing allocation/rounding/
        // reconciliation machinery produces the final per-line figures -- never a second, parallel
        // calculation path, and DISC-006 (sum of net_line_amount = grand_total) holds by the same
        // construction it always does.
        $discountBeneficiary = null;
        $statutoryRule = $payload['statutory_discount']['rule'] ?? 'STANDARD_20';
        if (isset($payload['statutory_discount'])) {

            // Stage 38: the 5% basic-necessities rule (JAO 24-02) keeps VAT, so no reclassification below.
            $statutoryDiscountAmount = $statutoryRule === 'BNPC_5'
                ? $this->statutoryDiscountCalculator->computeBasicNecessitiesDiscount(
                    $calculation->grandTotal,
                    Money::fromApiString((string) ($payload['statutory_discount']['weekly_discount_used'] ?? '0.00')),
                )
                : $this->statutoryDiscountCalculator->computeDiscount(
                    $calculation->taxableSales,
                    $calculation->vatAmount,
                    $calculation->vatExemptSales->add($calculation->zeroRatedSales)->add($calculation->nonVatSales),
                );

            if ($statutoryRule === 'STANDARD_20' && $taxRegistrationType === 'VAT') {
                $lines = array_map(
                    fn (SaleLineInput $line) => $line->taxClassification === 'VATABLE'
                        ? new SaleLineInput(
                            $line->lineNumber, $line->quantity, $line->unitPrice,
                            $line->lineDiscountAmount, $line->orderDiscountEligible, 'VAT_EXEMPT',
                        )
                        : $line,
                    $lines,
                );
            }

            $orderLevelDiscountAmount = $orderLevelDiscountAmount->add($statutoryDiscountAmount);
            $this->assertTheOrderDiscountHasALineToLandOn($lines, $orderLevelDiscountAmount, 'statutory_discount');
            $calculation = $this->financialCalculator->calculateSale($lines, $orderLevelDiscountAmount, $taxRegistrationType);

            // 'type' is printed verbatim by InvoiceSnapshotV2Renderer::beneficiaryBlock() ("Discount: <type>"),
            // so it is translated to plain English here rather than leaving the wire enum on the receipt.
            $discountBeneficiary = [
                'type' => match ($payload['statutory_discount']['type']) {
                    'SENIOR_CITIZEN' => 'Senior Citizen',
                    'PWD' => 'PWD',
                }.($statutoryRule === 'BNPC_5' ? ' (5% basic necessities)' : ''),
                'name' => $payload['statutory_discount']['name'],
                'id_number' => $payload['statutory_discount']['id_number'],
                'tin' => null,
            ];
        }

        // Server-authoritative payment sufficiency (invariant #8).
        $totalPayments = Money::zero();
        foreach ($payload['payments'] as $payment) {
            $amount = Money::fromApiString((string) $payment['amount']);
            if (! $amount->isPositive()) {
                throw InvalidPaymentTotalException::becauseNonPositive($amount->toApiString());
            }
            $totalPayments = $totalPayments->add($amount);
        }
        if ($totalPayments->lessThan($calculation->grandTotal)) {
            throw InsufficientPaymentException::forTotals($totalPayments->toApiString(), $calculation->grandTotal->toApiString());
        }

        if ($creditEmployee !== null) {
            // The till previews the total before a Senior Citizen / PWD discount, which only the server works out, so the amount it sent may be
            // higher than the real total. A credit payment is always exactly the grand total (CREDIT-001): it is recorded as such, and there is
            // no change on credit. The limit is checked against the real total, under the employee lock taken above.
            try {
                $this->creditLedger->assertWithinLimit($creditEmployee, $calculation->grandTotal, $soldAt);
            } catch (CreditLimitExceededException $exceeded) {
                // ADR-016 section 6: only a sale that would really go over the limit uses a supervisor approval, and then only that sale.
                // The grant is consumed here, under the employee lock taken above and in this same transaction, so one approval can
                // never cover two sales and a rolled-back sale leaves it unused. Without a token the refusal stands, as before.
                $overrideToken = $payload['credit_override_token'] ?? null;
                if ($overrideToken === null) {
                    throw $exceeded;
                }
                $lockOrder->acquire(LockableResource::OverrideGrant); // after the employee, before anything of the sale
                $overrideGrant = $this->creditOverrides->consume($overrideToken, $terminal, $cashierId, $creditEmployee, $calculation->grandTotal, $soldAt);
                $overrideLimit = ['limit' => $exceeded->details()['limit'], 'used' => $exceeded->details()['used']];
            }
            $payload['payments'] = [[
                'method' => 'CREDIT',
                'amount' => $calculation->grandTotal->toApiString(),
                'external_reference' => $payload['payments'][0]['external_reference'] ?? null,
            ]];
        }

        // ADR-003 step 5: insert sale, sale_item, payment.
        $sale = Sale::create([
            'store_id' => $storeId,
            'terminal_id' => $terminalId,
            'fiscal_day_id' => $fiscalDay->id,
            'shift_id' => $shift->id,
            'cashier_id' => $cashierId,
            'employee_id' => $creditEmployee?->id,
            // Stage 6C ruling (stage-6c-sale-finalization.md SS7 gate 1,
            // APPROVED): transaction_number is a separate operational
            // reference, never derived from sale.id (a UUIDv7 via
            // HasUuids serves database identity; these are deliberately
            // different identifiers for different purposes). Format is
            // "T-" + a ULID -- the prefix keeps this visually
            // unmistakable from invoices.invoice_number ("000123") in
            // logs, receipts, and support conversations. Generated
            // exactly once per genuine execution, inside this same
            // authoritative transaction (never on a replay -- see
            // finalize()'s idempotency wrapping); satisfies the frozen
            // UNIQUE(store_id, transaction_number) scope (Stage 5
            // instruction §64) without a retry-on-conflict loop, and is
            // never a fiscal counter or a chronology guarantee --
            // sold_at/database timestamps and InvoiceSeries remain
            // authoritative for those.
            'transaction_number' => 'T-'.Str::ulid(),
            'sold_at' => $soldAt,
            'subtotal' => $calculation->subtotal->toApiString(),
            'order_level_discount_amount' => $calculation->orderLevelDiscountAmount->toApiString(),
            'discount_total' => $calculation->discountTotal->toApiString(),
            'taxable_sales' => $calculation->taxableSales->toApiString(),
            'vat_exempt_sales' => $calculation->vatExemptSales->toApiString(),
            'zero_rated_sales' => $calculation->zeroRatedSales->toApiString(),
            'vat_amount' => $calculation->vatAmount->toApiString(),
            'non_vat_sales' => $calculation->nonVatSales->toApiString(),
            'grand_total' => $calculation->grandTotal->toApiString(),
            'status' => 'COMPLETED',
            'idempotency_key' => $idempotencyKey,
            'buyer_name' => $payload['buyer_name'] ?? null,
            'buyer_address' => $payload['buyer_address'] ?? null,
            'buyer_tin' => $payload['buyer_tin'] ?? null,
            'buyer_business_style' => $payload['buyer_business_style'] ?? null,
            'document_mode' => $documentMode->value,
        ]);

        $createdSelections = [];
        foreach ($lines as $line) {
            $lineResult = $calculation->lines[$line->lineNumber];
            $spec = $specs[$line->lineNumber - 1];
            $product = $spec['product'];

            $saleItem = SaleItem::create([
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'line_number' => $lineResult->lineNumber,
                'product_name_snapshot' => $spec['name'],
                'sku_snapshot' => $product->sku,
                'barcode_snapshot' => $product->barcode,
                'unit_of_measure_snapshot' => $product->unit_of_measure,
                'quantity' => $lineResult->quantity->toApiString(),
                'unit_price_snapshot' => $lineResult->unitPrice->toApiString(),
                'gross_line_amount' => $lineResult->grossLineAmount->toApiString(),
                'line_discount_amount' => $lineResult->lineDiscountAmount->toApiString(),
                'order_discount_eligible' => $lineResult->orderDiscountEligible,
                'allocated_order_discount_amount' => $lineResult->allocatedOrderDiscountAmount->toApiString(),
                'net_line_amount' => $lineResult->netLineAmount->toApiString(),
                'tax_classification_snapshot' => $lineResult->taxClassification,
                // TaxCalculator's frozen VAT rate constant (0.12) is the
                // only nonzero rate this domain currently has -- every
                // non-VATABLE classification always has tax_amount = 0.
                'tax_rate_snapshot' => $lineResult->taxClassification === 'VATABLE' ? '0.1200' : '0.0000',
                'taxable_base' => $lineResult->taxableBase->toApiString(),
                'tax_amount' => $lineResult->taxAmount->toApiString(),
                'unit_cost_snapshot' => $product->cost,
                // ADR-016 section 3: null on every ordinary line except the menu path of a product placed in a menu group.
                'menu_group_path_snapshot' => $spec['menu_group_path'],
                'meal_id' => $spec['meal']?->mealId,
                'meal_name_snapshot' => $spec['meal']?->mealName,
                'parent_line_number' => $spec['parent_line_number'],
                // ADR-017 section 3: for an ala carte line drawn from a dish's daily pool, the portions drawn per unit at the time of the sale.
                'stock_portion_snapshot' => $this->alaCartePortion($stockLines, $line->lineNumber - 1),
            ]);

            foreach ($spec['meal']?->selections ?? [] as $selectionIndex => $selection) {
                $createdSelections[$line->lineNumber - 1][$selectionIndex] = SaleItemSelection::create([
                    'sale_item_id' => $saleItem->id,
                    'group_name_snapshot' => $selection['group_name'],
                    'option_label_snapshot' => $selection['option_label'],
                    'dish_id' => $selection['dish_id'],
                    'dish_name_snapshot' => $selection['dish_name'],
                    'dish_category_snapshot' => $selection['dish_category_name'],
                    'price_snapshot' => $selection['price']?->toApiString(),
                    'sort_order' => $selection['sort_order'],
                    // ADR-017 section 5: the portions of the dish's pool this chosen dish drew (NULL when the dish counts no daily stock).
                    'stock_portion_snapshot' => $selection['stock_portion'] ?? null,
                ]);
            }
        }

        foreach ($payload['payments'] as $payment) {
            Payment::create([
                'sale_id' => $sale->id,
                'method' => $payment['method'],
                'amount' => (string) $payment['amount'],
                'reference_note' => $payment['external_reference'] ?? null,
                'recorded_at' => $soldAt,
            ]);
        }

        // CREDIT-004: the charge is written in the sale's own transaction, in the period the sale's local calendar date falls in.
        if ($creditEmployee !== null) {
            $this->creditLedger->recordCharge($creditEmployee, $sale, $calculation->grandTotal, $soldAt, $overrideGrant?->id);
            if ($overrideGrant !== null) {
                $this->creditOverrides->recordUsed($storeId, $cashierId, $terminalId, $overrideGrant, $overrideLimit + [
                    'sale_id' => $sale->id, 'employee_code' => $creditEmployee->employee_code, 'amount' => $calculation->grandTotal->toApiString(),
                    'max_amount' => (string) $overrideGrant->max_amount,
                ]);
            }
        }

        $saleItems = $sale->items()->get();

        if ($slipMode) {
            // ADR-016 section 7: no fiscal installation, no invoice series, no invoice row. One sale_slips row, numbered from the
            // terminal's own counter in this same transaction, so a rolled-back sale leaves no gap in the committed slips.
            $slipNumber = $this->slipNumberAllocator->allocate($terminalId, $terminal->terminal_code, $lockOrder);
            $storeSettings = DB::table('store_settings')->where('store_id', $storeId)->first();
            $slip = SaleSlip::create([
                'store_id' => $storeId,
                'sale_id' => $sale->id,
                'terminal_id' => $terminalId,
                'slip_number' => $slipNumber['number'],
                'slip_sequence' => $slipNumber['sequence'],
                'slip_snapshot_json' => $this->slipSnapshotBuilder->build(
                    $sale,
                    $saleItems,
                    $payload['payments'],
                    $slipNumber['number'],
                    $terminal->terminal_code,
                    ($storeSettings->business_name ?? '') !== '' ? $storeSettings->business_name : (string) DB::table('stores')->where('id', $storeId)->value('name'),
                    (string) User::whereKey($cashierId)->value('name'),
                    $storeSettings->slip_footer ?? null,
                    $creditEmployee === null ? null : ['code' => $creditEmployee->employee_code, 'name' => $creditEmployee->fullName()],
                ),
            ]);
            $documentMetadata = ['slip_number' => $slip->slip_number, 'document_mode' => 'SLIP'] + ($taxRegistrationAssumed ? ['tax_registration_assumed' => 'NON_VAT'] : []);
        } else {
            // ADR-003 step 6: allocate the invoice number, insert invoice.
            $allocated = $this->invoiceSeriesAllocator->allocateForFiscalInstallation($storeId, $fiscalInstallationId, $lockOrder);

            $storeSettings = DB::table('store_settings')->where('store_id', $storeId)->first();

            $invoiceSnapshot = [
                'schema_version' => 2,
                'sale_id' => $sale->id,
                'invoice_number' => $allocated->formattedNumber,
                'issued_at' => $soldAt->toIso8601String(),
                'seller_registered_name' => $storeSettings->registered_name ?? null,
                'seller_tin' => $storeSettings->tin ?? null,
                'seller_address' => $storeSettings->business_address ?? null,
                // Optional, additive keys of schema_version 1: an invoice issued before these existed simply lacks
                // them and its renderer prints nothing for them (ADR-006). Header and footer are the store's own
                // free text (Module B); the branch code is part of the seller's identity.
                'seller_branch_code' => $storeSettings->branch_code ?? null,
                'invoice_header' => $storeSettings->invoice_header ?? null,
                'invoice_footer' => $storeSettings->invoice_footer ?? null,
                'tax_registration_type' => $taxRegistrationType,
                'terminal_code' => $terminal->terminal_code,
                'buyer_name' => $sale->buyer_name,
                'buyer_address' => $sale->buyer_address,
                'buyer_tin' => $sale->buyer_tin,
                'buyer_business_style' => $sale->buyer_business_style,
                'items' => $saleItems->map(fn (SaleItem $i) => [
                    'line_number' => $i->line_number,
                    'product_name' => $i->product_name_snapshot,
                    'quantity' => $i->quantity,
                    'unit_price' => $i->unit_price_snapshot,
                    'net_line_amount' => $i->net_line_amount,
                    'tax_classification' => $i->tax_classification_snapshot,
                    'tax_amount' => $i->tax_amount,
                ])->all(),
                'subtotal' => $sale->subtotal,
                'discount_total' => $sale->discount_total,
                'taxable_sales' => $sale->taxable_sales,
                'vat_exempt_sales' => $sale->vat_exempt_sales,
                'zero_rated_sales' => $sale->zero_rated_sales,
                'vat_amount' => $sale->vat_amount,
                'non_vat_sales' => $sale->non_vat_sales,
                'grand_total' => $sale->grand_total,
                // Schema version 2 (docs/06-backend/stage-24-owner-decisions.md, decision 4): everything above is version
                // 1's shape. These four are new and nullable. The registration data is copied from the terminal's
                // fiscal installation as it stood at the moment of sale, so a later change never rewrites an issued
                // invoice; nothing is invented for a terminal that has none on file.
                'registration' => $this->registrationSnapshot($fiscalInstallationId, $soldAt->toDateString()),
                'payments' => array_map(fn (array $payment) => ['method' => $payment['method'], 'amount' => (string) $payment['amount']], $payload['payments']),
                'amount_tendered' => $tendered = $this->sumAmounts($payload['payments']),
                'change' => bccomp($tendered, $sale->grand_total, 2) === 1 ? bcsub($tendered, $sale->grand_total, 2) : '0.00',
                'discount_beneficiary' => $discountBeneficiary,
            ] + ($creditEmployee === null ? [] : [
                // Additive and present ONLY on a credit sale, so every other invoice snapshot is byte-for-byte what it always was. The renderer
                // prints "Charged to" in the payment section (ADR-016 slice 3.2).
                'credit_employee' => ['code' => $creditEmployee->employee_code, 'name' => $creditEmployee->fullName()],
            ]);

            $invoice = Invoice::create([
                'store_id' => $storeId,
                'sale_id' => $sale->id,
                'invoice_series_id' => $allocated->invoiceSeriesId,
                'fiscal_installation_id' => $fiscalInstallationId,
                'invoice_number' => $allocated->formattedNumber,
                'issued_at' => $soldAt,
                'terminal_id' => $terminalId,
                'seller_registered_name_snapshot' => $storeSettings->registered_name ?? '',
                'tax_registration_type_snapshot' => $taxRegistrationType,
                'terminal_code_snapshot' => $terminal->terminal_code,
                'invoice_snapshot_json' => $invoiceSnapshot,
            ]);

            $documentMetadata = ['invoice_number' => $allocated->formattedNumber];
        }

        // ADR-003 step 7: one SALE-type stock_movement per sale_item,
        // all against the resolved default location. Written through the
        // StockLedger so stock_balances moves in the same transaction
        // (invariant #44); it was previously left untouched by sales.
        //
        // Stage 28 (owner-approved exception to this frozen file): all of the sale's movements go to the ledger in ONE
        // call, which writes them in the canonical stock order (location, then product) instead of the order the
        // cashier scanned. Each write holds its balance row's lock until commit, so two transactions that took the same
        // two rows in opposite orders would deadlock; PostgreSQL's own advice is to acquire locks in a consistent
        // order. The movements themselves are unchanged: still one per sale line.
        // docs/06-backend/stage-28-stock-write-ordering.md.
        //
        // ADR-017 (slice A): with blocking ON the demanded rows are locked first, in that same canonical order, and the decision is taken on
        // what they hold. Short and no approval: the sale is refused and the whole transaction rolls back (no sale, number, payment, credit
        // entry or movement; the idempotency reservation goes with it, so the same key can be sent again once stock is entered). Short with
        // a valid manager approval: the grant is consumed (only now that a shortfall really exists) and the sale goes through into negative
        // stock, recorded as oversold. Not short: the grant, if one was presented, is left untouched.
        $lockOrder->acquire(LockableResource::StockBalance);
        if ($stockRules->blockSaleWithoutStock) {
            // Every stock row the sale writes, running or daily, locked in the one canonical order (product, then stock date).
            $onHand = $this->stockLedger->lockKeys($locationId, array_map(fn (array $stockLine): array => ['product_id' => $stockLine['product_id'], 'stock_date' => $stockLine['stock_date']], $stockLines));
            $shortfalls = $this->stockDemands->shortfalls($stockDemands, $onHand);
            if ($shortfalls !== []) {
                if ($stockOverrideToken === null) {
                    throw InsufficientStockException::forShortfalls($shortfalls, $stockRules->overrideAvailable());
                }
                $stockGrant = $this->stockOverrides->consume($stockOverrideGrant, $terminal, $cashierId, $shortfalls, $sale->id, $soldAt);
                $this->stockOverrides->recordUsed($storeId, $cashierId, $terminalId, $stockGrant, $sale->id, $shortfalls);
            }
        }

        $saleItemsByLine = $saleItems->keyBy('line_number');
        $this->stockLedger->recordMany(array_map(function (array $stockLine) use ($saleItemsByLine, $createdSelections, $locationId, $terminalId, $cashierId): array {
            $saleItem = $saleItemsByLine[$stockLine['spec'] + 1];
            $selection = $stockLine['selection'] === null ? null : $createdSelections[$stockLine['spec']][$stockLine['selection']];

            return [
                'product_id' => $stockLine['product_id'],
                'location_id' => $locationId,
                'terminal_id' => $terminalId,
                'movement_type' => 'SALE',
                'quantity' => $stockLine['quantity'],
                'reference_type' => $selection === null ? 'sale_item' : 'sale_item_selection',
                'reference_id' => $selection === null ? $saleItem->id : $selection->id,
                // A pool draw has no unit cost of its own (the dish is not a bought product).
                'unit_cost' => $stockLine['kind'] === 'DISH' ? null : $saleItem->unit_cost_snapshot,
                'created_by' => $cashierId,
                'stock_date' => $stockLine['stock_date'],
            ];
        }, $stockLines));

        if ($creditEmployee !== null) {
            $documentMetadata += ['employee_id' => $creditEmployee->id, 'employee_code' => $creditEmployee->employee_code, 'payment_method' => 'CREDIT'];
        }

        // ADR-003 step 8: audit_event + electronic_journal_entry (ADR-005:
        // synchronous, same transaction, never queued).
        $auditEvent = AuditEvent::create([
            'store_id' => $storeId,
            'event_type' => 'SALE_FINALIZED',
            'actor_user_id' => $cashierId,
            'terminal_id' => $terminalId,
            'entity_type' => 'sale',
            'entity_id' => $sale->id,
            'after_metadata' => ['sale_id' => $sale->id] + $documentMetadata,
        ]);

        // The electronic journal is an invoice-mode artifact (ADR-016 section 7): a slip sale writes the audit event above and no journal entry.
        if (! $slipMode) {
            ElectronicJournalEntry::create([
                'store_id' => $storeId,
                'terminal_id' => $terminalId,
                'event_type' => 'INVOICE',
                'source_type' => 'invoice',
                'source_id' => $invoice->id,
                'audit_event_id' => $auditEvent->id,
                'payload_json' => $invoiceSnapshot,
            ]);
        }

        // domain-model.md SS2.10's reserved DISCOUNT_APPLIED type, written once per sale (not per line) --
        // the DISCOUNT_OVERRIDE check above already gated the write; this is its audit trail. A sale with
        // no discount writes nothing here, matching ProductAuditor's "a save that changes nothing writes
        // nothing" discipline.
        if (! $calculation->discountTotal->isZero()) {
            AuditEvent::create([
                'store_id' => $storeId,
                'event_type' => 'DISCOUNT_APPLIED',
                'actor_user_id' => $cashierId,
                'terminal_id' => $terminalId,
                'entity_type' => 'sale',
                'entity_id' => $sale->id,
                'after_metadata' => array_filter([
                    'sale_id' => $sale->id,
                    ...array_intersect_key($documentMetadata, ['invoice_number' => true, 'slip_number' => true]),
                    'line_discount_total' => $calculation->discountTotal->subtract($calculation->orderLevelDiscountAmount)->toApiString(),
                    'order_level_discount_amount' => $calculation->orderLevelDiscountAmount->toApiString(),
                    'discount_total' => $calculation->discountTotal->toApiString(),
                    // Stage 36: present only when this sale carried a Senior Citizen/PWD discount, so an
                    // ordinary discount's audit row is unchanged from before this stage.
                    'statutory_discount_type' => $discountBeneficiary['type'] ?? null,
                    'statutory_discount_beneficiary_name' => $discountBeneficiary['name'] ?? null,
                    'statutory_discount_rule' => $discountBeneficiary !== null ? $statutoryRule : null,
                    'statutory_weekly_discount_used' => $statutoryRule === 'BNPC_5' ? ($payload['statutory_discount']['weekly_discount_used'] ?? '0.00') : null,
                ], fn ($value) => $value !== null),
            ]);
        }

        // ADR-003 step 9 (commit) happens implicitly when
        // IdempotencyService::execute()'s enclosing transaction commits.
        return new OperationOutcome(resultType: 'sale', resultResourceId: $sale->id);
    }

    /**
     * CREDIT-001. A sale is either all CREDIT plus its employee, or has no CREDIT payment and no employee.
     *
     * @param  array<string, mixed>  $payload
     */
    private function creditEmployeeId(array $payload): ?string
    {
        $payments = array_values($payload['payments']);
        $employeeId = $payload['employee_id'] ?? null;
        $credit = array_values(array_filter($payments, fn (array $payment) => $payment['method'] === 'CREDIT'));

        if ($credit === []) {
            if (($payload['credit_override_token'] ?? null) !== null) {
                throw CreditTenderException::overrideWithoutCredit();
            }

            return $employeeId === null ? null : throw CreditTenderException::employeeWithoutCredit();
        }
        if (count($payments) !== 1) {
            throw CreditTenderException::mixedWithOtherTender();
        }

        return $employeeId ?? throw CreditTenderException::employeeRequired();
    }

    /**
     * The machine registration data on file for a fiscal installation on a given date: MIN and PTU from its Permit to
     * Use, accreditation number and validity, machine serial and software version. Absent data is null, never guessed.
     *
     * @return array<string, string|null>
     */
    private function registrationSnapshot(string $fiscalInstallationId, string $onDate): array
    {
        $effective = fn ($model) => $model::where('fiscal_installation_id', $fiscalInstallationId)
            ->where('effective_from', '<=', $onDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $onDate))
            ->orderByDesc('effective_from')
            ->first();

        $installation = FiscalInstallation::find($fiscalInstallationId);
        $permit = $effective(FiscalInstallationPermitToUse::class);
        $accreditation = $effective(FiscalInstallationAccreditation::class);

        return [
            'min' => $permit?->min,
            'machine_serial_number' => $installation?->machine_serial_number,
            'software_version' => $installation?->software_version,
            'ptu_number' => $permit?->number,
            'ptu_date' => $permit?->date?->toDateString(),
            'accreditation_number' => $accreditation?->number,
            'accreditation_date' => $accreditation?->date?->toDateString(),
            'accreditation_valid_from' => $accreditation?->effective_from?->toDateString(),
            'accreditation_valid_to' => $accreditation?->effective_to?->toDateString(),
        ];
    }

    /**
     * The portions per unit an ala carte line draws from its dish's daily pool, or null when the line draws from none.
     *
     * @param  list<array<string, mixed>>  $stockLines
     */
    private function alaCartePortion(array $stockLines, int $specIndex): ?string
    {
        foreach ($stockLines as $stockLine) {
            if ($stockLine['spec'] === $specIndex && $stockLine['selection'] === null && $stockLine['kind'] === 'DISH') {
                return $stockLine['portion'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item  the request item the meal came from
     * @return array<string, mixed>
     */
    private function mealSpec(ResolvedMealLine $line, array $item, string $lineDiscount, ?int $parentLineNumber): array
    {
        return [
            'product' => $line->product,
            'quantity' => (string) $item['quantity'],
            'unit_price' => $line->unitPrice,
            'line_discount' => $lineDiscount,
            'eligible' => (bool) ($item['order_discount_eligible'] ?? true),
            'meal' => $line,
            'parent_line_number' => $parentLineNumber,
            'name' => $line->description,
            'menu_group_path' => $line->menuGroupPath,
        ];
    }

    /**
     * The menu path text of every menu group the plain products of this sale sit in, so a line records where it was sold.
     *
     * @param  Collection<string, Product>  $products
     * @return array<string, ?string>
     */
    private function menuGroupPaths($products): array
    {
        $ids = $products->pluck('menu_group_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return MenuGroup::with('parent')->whereIn('id', $ids)->get()->mapWithKeys(fn (MenuGroup $group) => [$group->id => MenuGroupPath::of($group)])->all();
    }

    /** @param  list<array<string, mixed>>  $payments */
    private function sumAmounts(array $payments): string
    {
        return array_reduce($payments, fn (string $carry, array $payment) => bcadd($carry, (string) $payment['amount'], 2), '0.00');
    }

    /**
     * An order-level discount is allocated across the lines flagged order_discount_eligible (invariants.md #66). With none
     * flagged, DiscountAllocator cannot place it and used to throw a bare InvalidArgumentException, which surfaced as a
     * 500. It is a bad request, answered as a validation error on the field that carried the discount.
     *
     * @param  array<int, SaleLineInput>  $lines
     */
    private function assertTheOrderDiscountHasALineToLandOn(array $lines, Money $discount, string $field): void
    {
        if ($discount->isZero()) {
            return;
        }

        foreach ($lines as $line) {
            if ($line->orderDiscountEligible) {
                return;
            }
        }

        throw ValidationException::withMessages([$field => 'None of the items on this sale can take an order-level discount, so there is nothing for it to apply to.']);
    }
}
