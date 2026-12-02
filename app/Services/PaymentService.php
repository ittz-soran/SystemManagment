<?php

namespace App\Services;

use App\Models\AccountTransaction;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Section 4: money in and out of the till.
 *
 * The amount is always positive; `direction` says which way it moved. `out` is a
 * cash refund to a customer or a payment to a supplier; `in` is a customer
 * paying an invoice or cash back from a supplier.
 */
class PaymentService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private LedgerService $ledger,
    ) {}

    public function record(
        Model $payable,
        int $amount,
        string $direction,
        User $user,
        string $method = 'cash',
        ?Carbon $paidAt = null,
        ?string $notes = null,
        ?int $foreignAmount = null,
        ?int $exchangeRate = null,
        int $rateDifference = 0,
        ?string $receiptNo = null,
    ): Payment {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Payments must be recorded inside a transaction.');
        }

        if ($amount <= 0) {
            throw new RuntimeException('Payment amounts are always positive; direction carries the sign.');
        }

        return Payment::create([
            'document_no' => $this->numbers->next(DocumentNumberService::PREFIX_PAYMENT),
            // One of several taken at once — Section 9, 2026-12-02. Null for
            // a payment made on its own.
            'receipt_no' => $receiptNo,
            'payable_type' => $this->payableType($payable),
            'payable_id' => $payable->getKey(),
            'amount' => $amount,
            // A payment on a dollar purchase — Section 6: the dollars typed,
            // the rate they were paid at, and what that rate cost beyond the
            // purchase's own. Null, null and nothing for every other payment.
            'foreign_amount' => $foreignAmount,
            'exchange_rate' => $exchangeRate,
            'rate_difference' => $rateDifference,
            'direction' => $direction,
            'payment_method' => $method,
            'paid_at' => $paidAt ?? now(),
            'user_id' => $user->id,
            'notes' => $notes,
        ]);
    }

    /**
     * Section 8b: undo a payment — the reversal, then the hidden record. A
     * payment that settled a debt put money against it; removing it puts the
     * debt back. One way to do it, for a payment deleted on its own page and
     * for every payment of a receipt deleted whole (Section 9, 2026-12-02).
     */
    public function remove(Payment $payment, User $user): void
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('Payments must be removed inside a transaction.');
        }

        $payable = $payment->payable;

        if ($this->inDollars($payment)) {
            $locked = Purchase::whereKey($payable->id)->lockForUpdate()->firstOrFail();
            $payment->delete();
            $this->bringTheLedgerTo($locked, $user,
                __('Reversal of :document', ['document' => $payment->document_no]));

            return;
        }

        $account = $this->settlingAccount($payable, $payment->direction);

        if ($account) {
            $this->ledger->post(
                account: $account,
                type: AccountTransaction::TYPE_PAYMENT,
                // The opposite of what recording it posted: what it
                // settled, which on a dollar purchase is not what left.
                amount: $payment->settled(),
                reference: $payable,
                user: $user,
                notes: __('Reversal of :document', ['document' => $payment->document_no]),
            );
        }

        $payment->delete();
    }

    /**
     * The account a payment moves, or null when it moves none.
     *
     * The ledger only follows the two cases that settle a debt: a customer
     * paying their invoice, or the shop paying a supplier. A refund's effect was
     * already recorded by the return that caused it, and money going the other
     * way on a document — change handed back when a cart is edited down — is
     * the till moving, not the debt.
     *
     * Both recording and deleting a payment read this one method, so a deletion
     * reverses exactly what the recording posted and never a penny else.
     */
    public function settlingAccount(?Model $payable, string $direction): ?Model
    {
        return match (true) {
            $payable instanceof Sale && $direction === Payment::DIRECTION_IN => $payable->customer()->firstOrFail(),
            $payable instanceof Purchase && $direction === Payment::DIRECTION_OUT => $payable->supplier()->firstOrFail(),
            default => null,
        };
    }

    /** Money out on a purchase owed in dollars — the payments the dollar box edits. */
    public function inDollars(Payment $payment): bool
    {
        return $payment->payable instanceof Purchase
            && $payment->payable->owedIn() !== null
            && $payment->direction === Payment::DIRECTION_OUT;
    }

    /**
     * Bring the supplier's account to what this dollar purchase still owes.
     *
     * ⚠️ **Not "post minus what the payment settled".** A supplier's balance
     * stops at zero, so a payment that went past it only ever applied part of
     * itself: PUR-00059's 24,000, paid before this, applied 23,360 against a
     * supplier owed nothing else. Putting back the payment's own figure would
     * invent 640 owed. So the purchase's postings are summed as the ledger
     * applied them and moved to what is owed now — the purchase less what its
     * payments settled — the way an edited purchase is re-posted. An old
     * payment corrected here comes out right whichever way it went in.
     */
    public function bringTheLedgerTo(Purchase $purchase, User $user, string $notes): void
    {
        $supplier = $purchase->supplier()->firstOrFail();

        $applied = (int) AccountTransaction::query()
            ->where('accountable_type', 'supplier')
            ->where('accountable_id', $supplier->id)
            ->where('reference_type', 'purchase')
            ->where('reference_id', $purchase->id)
            ->sum('amount');

        $this->ledger->post(
            account: $supplier,
            type: AccountTransaction::TYPE_PAYMENT,
            amount: ($purchase->grand_total - $purchase->amountPaid()) - $applied,
            reference: $purchase,
            user: $user,
            notes: $notes,
        );
    }

    private function payableType(Model $payable): string
    {
        return match ($payable::class) {
            Sale::class => 'sale',
            Purchase::class => 'purchase',
            SaleReturn::class => 'sale_return',
            PurchaseReturn::class => 'purchase_return',
            default => throw new RuntimeException('Unsupported payable: '.$payable::class),
        };
    }
}
