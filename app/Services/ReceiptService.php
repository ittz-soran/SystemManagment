<?php

namespace App\Services;

use App\Models\AccountTransaction;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Support\DocumentDues;
use App\Support\SupplierCredit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * One payment over several documents — PROJECT_DOC Section 9, Soran,
 * 2026-12-02: *"when customer want pay 25000 to decrease on his acc i cant
 * directly -25,000 to acc because this 34,000 not all on one invoice"*.
 *
 * A receipt is not a document of its own. It is ordinary payments, one per
 * invoice or purchase that gets something, each recorded and posted exactly as
 * a payment made from that document's own page — and all carrying one
 * `RCP-` number. Everything is read from those payments, live: correct or
 * delete one on its own page and the receipt follows.
 */
class ReceiptService
{
    public function __construct(
        private PaymentService $payments,
        private LedgerService $ledger,
        private DocumentNumberService $numbers,
    ) {}

    /**
     * What a customer or supplier still owes, document by document, oldest
     * first.
     *
     * ⚠️ Each figure is the document's own `amountDue()` — the arithmetic the
     * aged-debt report uses, never a second version of it in SQL. Its third
     * term is the credit returns APPLIED, which has been a bug once already;
     * see AgedDebtService.
     *
     * @return Collection<int, object>
     */
    public function open(Customer|Supplier $party): Collection
    {
        $documents = $this->documents($party)->get();

        // What each owes, asked for all of them at once — Section 8b.
        DocumentDues::load($documents);

        return $documents
            ->map(fn (Sale|Purchase $document) => $this->line($document))
            ->filter(fn (object $line) => $line->due > 0)
            ->values();
    }

    /**
     * The part of a balance no open document accounts for.
     *
     * Shown rather than hidden, as on the aged-debt report: nothing writes an
     * opening balance today, so in a healthy shop this is zero, and anything
     * else means the ledger and the documents disagree.
     */
    public function notOnADocument(Customer|Supplier $party, Collection $open): int
    {
        return (int) $party->balance - (int) $open->sum('due') + $this->held($party);
    }

    /**
     * What a supplier is holding for the shop (Section 7, *Money the supplier
     * keeps*) — it takes the balance below what the purchases owe, and is
     * shown as its own line rather than as a part of the balance no document
     * holds. Never below zero here: money paid that nothing accounts for is
     * the health check's to name, not this table's.
     */
    public function held(Customer|Supplier $party): int
    {
        return $party instanceof Supplier ? max(0, SupplierCredit::held($party)) : 0;
    }

    /**
     * Oldest first: what each open document takes of an amount.
     *
     * The rule the payment form fills its boxes by, as it is typed, and what
     * a save with no boxes falls back to. A dollar purchase takes nothing — it
     * is paid on its own page, in dollars (Section 6).
     *
     * @return array<int, int> document id => base units
     */
    public function split(Collection $open, int $amount): array
    {
        $shares = [];

        foreach ($open as $line) {
            if (! $line->takes || $amount <= 0) {
                continue;
            }

            $shares[$line->document->id] = min($amount, $line->due);
            $amount -= $shares[$line->document->id];
        }

        return $shares;
    }

    /**
     * Take one payment over several documents and give back its receipt number.
     *
     * @param  array<int, int>  $shares  document id => base units it takes
     */
    public function record(
        Customer|Supplier $party,
        array $shares,
        User $user,
        string $method,
        Carbon $paidAt,
        ?string $notes = null,
    ): string {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('A receipt must be recorded inside a transaction.');
        }

        if (books_closed_on($paidAt)) {
            throw new RuntimeException(__('Locked: this date is in a closed period.'));
        }

        foreach ($shares as $share) {
            if ($share < 0) {
                throw new RuntimeException(__('What goes on a document cannot be below zero.'));
            }
        }

        $shares = array_filter($shares, fn (int $share) => $share > 0);

        if ($shares === []) {
            throw new RuntimeException(__('Put something on at least one document.'));
        }

        /*
         * ⚠️ Locked, and only then asked what they owe. Two people taking money
         * for the same invoice at the same moment queue here; the second reads
         * what the first left, and is refused if it is no longer there.
         */
        $documents = $this->documents($party)
            ->whereKey(array_keys($shares))
            ->lockForUpdate()
            ->get();

        if ($documents->count() !== count($shares)) {
            throw new RuntimeException($party instanceof Customer
                ? __('That invoice is not one of this customer\'s.')
                : __('That purchase is not one of this supplier\'s.'));
        }

        // Every document checked before anything is written.
        foreach ($documents as $document) {
            if ($document instanceof Purchase && $document->owedIn() !== null) {
                throw new RuntimeException(__(':document is owed in :code, so it is paid on its own page.', [
                    'document' => $document->document_no,
                    'code' => $document->owedIn()->code,
                ]));
            }

            $due = $document->amountDue();

            if ($shares[$document->id] > $due) {
                throw new RuntimeException(__(':document owes only :due.', [
                    'document' => $document->document_no,
                    'due' => money($due),
                ]));
            }
        }

        /*
         * Section 7, *Money the supplier keeps*: a customer's ledger stops at
         * zero, so a receipt past what they owe in all — a return on another
         * invoice has already taken part off — would be dropped on the floor.
         * A supplier's does not stop; nothing is lost there.
         */
        if ($party instanceof Customer) {
            $owes = (int) Customer::whereKey($party->id)->lockForUpdate()->value('balance');

            if (array_sum($shares) > $owes) {
                throw new RuntimeException(__(':customer owes only :balance in all — a return on another invoice has already taken off the rest.', [
                    'customer' => $party->displayName(),
                    'balance' => money($owes),
                ]));
            }
        }

        $receiptNo = $this->numbers->next(DocumentNumberService::PREFIX_RECEIPT);
        $direction = $party instanceof Customer ? Payment::DIRECTION_IN : Payment::DIRECTION_OUT;

        // Oldest first, as the query ordered them, so the PAY numbers run in
        // the same order as the lines on the receipt.
        foreach ($documents as $document) {
            $share = $shares[$document->id];

            $this->payments->record(
                payable: $document,
                amount: $share,
                direction: $direction,
                user: $user,
                method: $method,
                paidAt: $paidAt,
                notes: $notes,
                receiptNo: $receiptNo,
            );

            // Exactly what a payment from the document's own page posts; the
            // receipt number is the note, so the statement says which one.
            $this->ledger->post(
                account: $this->payments->settlingAccount($document, $direction),
                type: AccountTransaction::TYPE_PAYMENT,
                amount: -$share,
                reference: $document,
                user: $user,
                notes: $receiptNo,
            );
        }

        return $receiptNo;
    }

    /**
     * A receipt, read from its payments; null when it has none left.
     */
    public function find(string $receiptNo): ?object
    {
        $payments = Payment::query()
            ->with(['user', 'payable' => fn ($morph) => $morph->morphWith([
                Sale::class => ['customer'],
                Purchase::class => ['supplier'],
            ])])
            ->where('receipt_no', $receiptNo)
            ->orderBy('id')
            ->get();

        if ($payments->isEmpty()) {
            return null;
        }

        $first = $payments->first();
        $party = $payments->map(fn (Payment $payment) => match (true) {
            $payment->payable instanceof Sale => $payment->payable->customer,
            $payment->payable instanceof Purchase => $payment->payable->supplier,
            default => null,
        })->filter()->first();

        return (object) [
            'number' => $receiptNo,
            'payments' => $payments,
            'party' => $party,
            'from_customer' => $first->direction === Payment::DIRECTION_IN,
            'total' => (int) $payments->sum('amount'),
            'paid_at' => $first->paid_at,
            'method' => $first->payment_method,
            'user' => $first->user,
            'notes' => $first->notes,
        ];
    }

    /**
     * Delete a receipt: every one of its payments, each with the same reversal
     * as deleting it on its own page (PaymentService::remove). All or nothing.
     */
    public function remove(string $receiptNo, User $user): void
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('A receipt must be removed inside a transaction.');
        }

        // The documents loaded with them: undoing each one reads its document.
        $payments = Payment::with('payable')->where('receipt_no', $receiptNo)->orderBy('id')->get();

        foreach ($payments as $payment) {
            if (books_closed_on($payment->paid_at)) {
                throw new RuntimeException(__('Locked: this date is in a closed period.'));
            }
        }

        foreach ($payments as $payment) {
            $this->payments->remove($payment, $user);
        }
    }

    /** A party's documents, oldest first. */
    private function documents(Customer|Supplier $party): Builder
    {
        return $party instanceof Customer
            ? Sale::query()->where('customer_id', $party->id)->orderBy('sale_date')->orderBy('id')
            : Purchase::query()->where('supplier_id', $party->id)->orderBy('purchase_date')->orderBy('id');
    }

    /** One row of the table: a document and what it still owes. */
    private function line(Sale|Purchase $document): object
    {
        $sale = $document instanceof Sale;
        $currency = $sale ? null : $document->owedIn();

        return (object) [
            'document' => $document,
            'date' => $sale ? $document->sale_date : $document->purchase_date,
            'total' => (int) ($sale ? $document->total_amount : $document->grand_total),
            'paid' => $document->amountPaid(),
            'returned' => $document->creditedByReturns(),
            'due' => $document->amountDue(),
            // Section 6: a dollar purchase is owed in dollars. Shown in them,
            // and left out of the split.
            'foreign' => $currency ? $document->inItsCurrency((int) $document->foreignDue()) : null,
            'takes' => $currency === null,
        ];
    }
}
