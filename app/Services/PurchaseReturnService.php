<?php

namespace App\Services;

use App\Models\AccountTransaction;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Support\SupplierCredit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Section 5: purchase returns are simpler than sale returns — one purchase_item
 * maps to exactly one batch, so there is no ordering question. Deduct from that
 * batch, not the oldest: you're returning those specific goods to that supplier.
 */
class PurchaseReturnService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private FifoService $fifo,
        private LedgerService $ledger,
        private PaymentService $payments,
        private PurchaseService $purchases,
    ) {}

    /**
     * @param  array<int, array{purchase_item_id: int, quantity: int, unit_price?: int,
     *          discount_share?: int}>  $lines
     */
    public function create(
        Purchase $purchase,
        array $lines,
        User $user,
        Carbon $returnDate,
        ?string $reason = null,
        string $paymentMethod = 'cash',
        bool $supplierKeepsTheRest = false,
    ): PurchaseReturn {
        $lines = array_values(array_filter($lines, fn (array $l) => ($l['quantity'] ?? 0) > 0));

        if ($lines === []) {
            throw new RuntimeException(__('Nothing to return — every line is zero.'));
        }

        if (books_closed_on($returnDate)) {
            throw new RuntimeException(__('Locked: this date is in a closed period.'));
        }

        return DB::transaction(function () use ($purchase, $lines, $user, $returnDate, $reason, $paymentMethod, $supplierKeepsTheRest) {
            $return = PurchaseReturn::create([
                'document_no' => $this->numbers->next(DocumentNumberService::PREFIX_PURCHASE_RETURN),
                'purchase_id' => $purchase->id,
                'supplier_id' => $purchase->supplier_id,
                'user_id' => $user->id,
                'total_amount' => 0,
                'return_date' => $returnDate,
                'reason' => $reason,
            ]);

            $occurredAt = $returnDate->copy()->setTimeFrom(now());
            $total = 0;

            $purchaseItems = PurchaseItem::whereIn('id', array_column($lines, 'purchase_item_id'))
                ->where('purchase_id', $purchase->id)
                ->orderBy('product_id')
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $ordered = collect($lines)->sortBy(
                fn (array $l) => [$purchaseItems[$l['purchase_item_id']]->product_id ?? 0, $l['purchase_item_id']]
            );

            foreach ($ordered as $line) {
                $purchaseItem = $purchaseItems[$line['purchase_item_id']]
                    ?? throw new RuntimeException(__('That line does not belong to this purchase.'));

                $quantity = (int) $line['quantity'];

                if ($quantity > $purchaseItem->returnableQuantity()) {
                    throw new RuntimeException(__('Only :count left to return on that line.', [
                        'count' => $purchaseItem->returnableQuantity(),
                    ]));
                }

                // Section 7: the credit is pre-filled at the full typed unit price.
                // The discount share defaults to 0 — Soran decides per return
                // whether the supplier credits proportionally.
                $unitPrice = (int) ($line['unit_price'] ?? $purchaseItem->unit_price);
                $discountShare = (int) ($line['discount_share'] ?? 0);

                $returnItem = PurchaseReturnItem::create([
                    'purchase_return_id' => $return->id,
                    'purchase_item_id' => $purchaseItem->id,
                    'product_id' => $purchaseItem->product_id,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount_share' => $discountShare,
                ]);

                $batch = StockBatch::where('purchase_item_id', $purchaseItem->id)->firstOrFail();

                $this->fifo->deductFromBatch(
                    batch: $batch,
                    quantity: $quantity,
                    purchaseReturnId: $return->id,
                    purchaseReturnItemId: $returnItem->id,
                    occurredAt: $occurredAt,
                    user: $user,
                );

                $purchaseItem->forceFill([
                    'quantity_returned' => $purchaseItem->quantity_returned + $quantity,
                ])->save();

                $total += $returnItem->creditTotal();
            }

            $return->forceFill(['total_amount' => $total])->save();

            $this->settleCredit($return, $purchase, $total, $user, $paymentMethod, $occurredAt, $supplierKeepsTheRest);

            $this->purchases->recalculateStatus($purchase->refresh());

            return $return->refresh();
        });
    }

    /**
     * Undo a return to a supplier: the goods come back onto the shelf, the
     * credit comes off, and the cash goes back out.
     *
     * The mirror image of deleting a sale return, and easier for a reason worth
     * writing down. A sale return puts units back on the shelf, so undoing it
     * has to take them away again — and somebody may already have bought them.
     * A purchase return sends units away, so undoing it puts them back into the
     * batch they left, which nobody else can have touched.
     */
    /**
     * @param  bool  $alreadyAuthorised  the caller holds the right to do this
     *                                   under a key of its own, so only the
     *                                   mechanical checks apply
     *
     * ⚠️ `$alreadyAuthorised` exists for exactly one caller — Soran,
     * 2026-09-24. Deleting a swap un-bills the supplier, because making one
     * billed them, and both sides of that power live under the `swaps.*` keys:
     * a shop can hand somebody the right to make a swap without also handing
     * them `purchase_returns.*`, and it must be able to hand them the undoing
     * too. It narrows nothing else — the batch checks and the closed-period
     * check still run, here and again inside the transaction.
     */
    public function delete(PurchaseReturn $return, User $user, bool $alreadyAuthorised = false): void
    {
        $asked = $alreadyAuthorised ? null : $user;

        $state = $return->canBeDeleted($asked);

        if (! $state['allowed']) {
            throw new RuntimeException($state['reason']);
        }

        DB::transaction(function () use ($return, $user, $asked) {
            // Section 8: re-checked inside the transaction. Between the page
            // loading and this running, someone else may have closed the books.
            $state = $return->fresh()->canBeDeleted($asked);

            if (! $state['allowed']) {
                throw new RuntimeException($state['reason']);
            }

            $movements = StockMovement::where('reference_type', StockMovement::REF_PURCHASE_RETURN)
                ->where('reference_id', $return->id)
                ->lockForUpdate()
                ->get();

            // Each movement is negative, so reversing adds the units back to the
            // batch they were taken from — the specific batch, never the oldest.
            $this->fifo->reverseMovements($movements);

            foreach ($return->items as $item) {
                $purchaseItem = PurchaseItem::whereKey($item->purchase_item_id)->lockForUpdate()->firstOrFail();

                $purchaseItem->forceFill([
                    'quantity_returned' => $purchaseItem->quantity_returned - $item->quantity,
                ])->save();
            }

            // Section 7: credit the supplier kept may already have paid for
            // something. Locked — after the lines, the order a return is made
            // in — then measured, and refused at the end if it has.
            $supplier = Supplier::whereKey($return->supplier_id)->lockForUpdate()->firstOrFail();
            $creditBefore = SupplierCredit::held($supplier);

            // Whatever the credit actually came off the supplier's balance goes
            // back on. Read rather than recomputed, because a balance floors at
            // zero and the credit may not have applied in full.
            $this->ledger->reverseDocument(
                account: $supplier,
                reference: $return,
                user: $user,
                notes: __('Reversal of :document', ['document' => $return->document_no]),
            );

            // The cash the supplier handed back goes out again. Soft-deleting
            // the inbound payment is the reversal — the till nets to where it was.
            $return->payments()->get()->each->delete();

            /*
             * ⚠️ **THE LINES GO, THE HEADER STAYS — Soran, 2026-09-29.**
             *
             * Section 8: a document's delete keeps its header as a tombstone
             * and drops its lines, which is exactly what PurchaseService does
             * with `purchase_items`. This did not, and the left-behind rows
             * pointed at `purchase_items` with `restrictOnDelete` — so deleting
             * the PURCHASE later hit the foreign key and put raw SQL on his
             * screen, with rule 3 unable to see the deleted return at all.
             *
             * Nothing reads a deleted document's lines: the audit that reads
             * deleted documents takes only `document_no` from the header, and
             * no document but a product can ever be restored.
             */
            $return->items()->delete();

            $return->delete();

            $this->purchases->recalculateStatus($return->purchase->refresh());

            SupplierCredit::refuseIfOverdrawn($supplier, $creditBefore);

            // The user is passed rather than left to auth(), so a delete driven
            // from a command or a test is attributed just as well as one from
            // the screen.
            app(ActivityLogger::class)->log(
                action: 'delete',
                module: 'purchase_returns',
                recordId: $return->id,
                description: __('Deleted purchase return :document', ['document' => $return->document_no]),
                user: $user,
            );
        });
    }

    /**
     * The credit comes off what the shop owes on purchases; whatever is left
     * over is either cash handed back or kept by the supplier.
     *
     * Section 4 said: if a return exceeds what you still owe — the purchase was
     * already paid — the balance clears to zero and the remainder is cash
     * received back from the supplier. Section 7, *Money the supplier keeps*,
     * Soran, 2026-12-18, adds the question — *"بەڵێ، هەمان پرسیار"* — and moves
     * what it can come off from the balance to what the supplier's purchases
     * still owe. They are the same figure until a supplier holds credit; then
     * the balance is the lower, and a return on a purchase that still owes
     * must come off that purchase, not come back as cash.
     */
    private function settleCredit(
        PurchaseReturn $return,
        Purchase $purchase,
        int $total,
        User $user,
        string $paymentMethod,
        Carbon $occurredAt,
        bool $supplierKeepsTheRest,
    ): void {
        // Locked before it is measured, so two returns at once queue here.
        $supplier = Supplier::whereKey($purchase->supplier_id)->lockForUpdate()->firstOrFail();

        // This return has no ledger rows yet, so it is not in the figure.
        $offPurchases = min($total, max(0, SupplierCredit::owedOnPurchases($supplier)));
        $rest = $total - $offPurchases;

        if ($offPurchases > 0) {
            $this->ledger->post(
                account: $supplier,
                type: AccountTransaction::TYPE_RETURN,
                amount: -$offPurchases,
                reference: $return,
                user: $user,
                notes: $return->document_no,
            );
        }

        if ($rest <= 0) {
            return;
        }

        if ($supplierKeepsTheRest) {
            // Not a credit to the purchase — `credit`, so creditedByReturns()
            // passes it by. The balance goes below what the purchases owe by
            // exactly this, which is what SupplierCredit reads back.
            $this->ledger->post(
                account: $supplier,
                type: AccountTransaction::TYPE_CREDIT,
                amount: -$rest,
                reference: $return,
                user: $user,
                notes: __('Kept by the supplier from :document', ['document' => $return->document_no]),
            );

            return;
        }

        $this->payments->record(
            payable: $return,
            amount: $rest,
            direction: Payment::DIRECTION_IN,
            user: $user,
            method: $paymentMethod,
            paidAt: $occurredAt,
            notes: __('Cash received back for :document', ['document' => $return->document_no]),
        );
    }
}
