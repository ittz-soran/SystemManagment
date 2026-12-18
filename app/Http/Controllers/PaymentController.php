<?php

namespace App\Http\Controllers;

use App\Models\AccountTransaction;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Supplier;
use App\Models\User;
use App\Rules\Amount;
use App\Services\LedgerService;
use App\Services\PaymentService;
use App\Support\DocumentLink;
use App\Support\Money;
use App\Support\MoneyInput;
use App\Support\SupplierCredit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Section 9: record money in or out against a specific sale or purchase —
 * a customer paying an invoice (`in`), paying a supplier (`out`), a cash refund
 * to a customer (`out`), or cash back from a supplier (`in`).
 */
class PaymentController extends Controller
{
    /**
     * What a payment can be against. `supplier` is money on account — Section
     * 7, *Money the supplier keeps*: from this screen, only money they hand
     * back; what they keep is written by paying a purchase past what it owes.
     */
    private const PAYABLES = ['sale', 'purchase', 'sale_return', 'purchase_return', 'supplier'];

    public function __construct(
        private PaymentService $payments,
        private LedgerService $ledger,
    ) {}

    public function index(Request $request): View
    {
        $payments = Payment::with('user', 'payable')
            // An archived period stays in the database and out of this list,
            // unless the reader asks for it.
            ->visible($request->boolean('archived'))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->when($request->filled('direction'), fn ($q) => $q->where('direction', $request->input('direction')))
            ->when($request->filled('method'), fn ($q) => $q->where('payment_method', $request->input('method')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('paid_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('paid_at', '<=', $request->date('to')))
            ->when($request->filled('search'), fn ($q) => $q->where('document_no', 'like', '%'.$request->input('search').'%'))
            ->paginate($request->user()->items_per_page)
            ->withQueryString();

        // Section 4: reports read the direction, so cash in and cash out stay
        // separate and legible.
        $base = fn () => Payment::query()
            // The same period the list is showing, or the totals would count
            // rows the reader cannot see.
            ->visible($request->boolean('archived'))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('paid_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('paid_at', '<=', $request->date('to')));

        // Section 8c: the toggle only appears when something is hidden.
        $archivedCount = (int) Payment::archivedOnly()->count();

        return view('payments.index', [
            'archivedCount' => $archivedCount,
            'payments' => $payments,
            'lens' => $request->user()->lens(),
            // Money only: a purchase paid from credit moved none (Section 7).
            'totalIn' => (int) $base()->movedMoney()->where('direction', Payment::DIRECTION_IN)->sum('amount'),
            'totalOut' => (int) $base()->movedMoney()->where('direction', Payment::DIRECTION_OUT)->sum('amount'),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        /*
         * The screen is opened from a document's Record payment button. With
         * none behind it — a typed address, an old bookmark — it answered with
         * an error page (the pre-sale review, 2026-12-18). It says where a
         * payment is recorded from instead. A document that is named and not
         * there is still a plain 404, from resolvePayable().
         */
        if (! in_array($request->string('payable_type')->toString(), self::PAYABLES, true)
            || $request->integer('payable_id') < 1) {
            return redirect()
                ->route('payments.index')
                ->with('error', __('A payment is recorded from its document. Open the sale or purchase and press Record payment.'));
        }

        $payable = $this->resolvePayable(
            $request->string('payable_type')->toString(),
            $request->integer('payable_id'),
        );

        return view('payments.create', [
            // Section 2b — which currency this person types and reads in.
            'lens' => $request->user()->lens(),
            'payable' => $payable,
            'payableType' => $request->string('payable_type')->toString(),
            'context' => $this->describe($payable),
            'owed' => $this->owedInDollars($payable),
            // Section 7, *Money the supplier keeps*: what a purchase can be
            // paid from, and what money back on account can be at most.
            'creditHeld' => $this->creditHeld($payable),
            'backUrl' => DocumentLink::url($payable, $request->user()),
        ]);
    }

    /**
     * Section 4: a payment is the only record of money actually moving, so it
     * gets a page of its own — the document it settles, the party it moved
     * between, and what it left owing.
     */
    public function show(Request $request, Payment $payment): View
    {
        // The payable is polymorphic, so the party hanging off it has to be
        // named per type — preventLazyLoading turns a miss into an exception,
        // which is the point: a financial page should never half-load.
        $payment->load(['user', 'payable' => fn ($morph) => $morph->morphWith([
            Sale::class => ['customer'],
            SaleReturn::class => ['customer'],
            Purchase::class => ['supplier'],
            PurchaseReturn::class => ['supplier'],
        ])]);

        return view('payments.show', [
            'lens' => $request->user()->lens(),
            'payment' => $payment,
            'party' => $this->party($payment->payable),
            // Money on account: what the supplier holds after it.
            'creditHeld' => $payment->payable instanceof Supplier ? SupplierCredit::held($payment->payable) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'payable_type' => ['required', Rule::in(self::PAYABLES)],
            'payable_id' => ['required', 'integer'],
        ]);

        $payable = $this->resolvePayable($request->string('payable_type')->toString(), $request->integer('payable_id'));

        // Section 6: a purchase owed in dollars is paid in dollars — and money
        // back on one that is overpaid comes in dinars (Section 7, *Money the
        // supplier keeps*: his PUR-00059).
        if ($payable instanceof Purchase && $payable->owedIn() !== null) {
            return $request->input('direction') === Payment::DIRECTION_IN
                ? $this->moneyBackOnADollarPurchase($request, $payable)
                : $this->storeInDollars($request, $payable);
        }

        $lens = $request->user()->lens();

        $data = $request->validate([
            'payable_type' => ['required', Rule::in(self::PAYABLES)],
            'payable_id' => ['required', 'integer'],
            // Section 4: the amount is always positive; direction carries the
            // sign. Section 2b: checked in whichever currency it was typed in,
            // with the floor still meaning one base unit.
            'amount' => ['required', new Amount($lens, min: 1)],
            'direction' => ['required', Rule::in([Payment::DIRECTION_IN, Payment::DIRECTION_OUT])],
            'payment_method' => ['required', Rule::in([...Payment::MONEY_METHODS, Payment::METHOD_CREDIT])],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            // Section 7, *Money the supplier keeps*: the answer to the question
            // a purchase paid past what it owes asks.
            'the_rest' => ['nullable', Rule::in(['back', 'keep'])],
        ]);

        // Section 2b: what the box held, as the base-currency integer stored.
        // A create has nothing that could be untouched, so no original.
        $data['amount'] = MoneyInput::fromRequest($request, 'amount', $lens);

        try {
            $said = DB::transaction(fn () => $this->take($payable, $data, $request->user()));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->to($this->documentUrl($payable))
            ->with('success', $said);
    }

    /**
     * Section 8: nothing dated before the closing date can be created. Editing
     * and deleting a payment asked this, and so did a receipt; recording one
     * from this screen did not, until the pre-sale review, 2026-12-18. Every
     * way the screen records money calls it first.
     */
    private function refuseAClosedDate(Carbon $paidAt): void
    {
        if (books_closed_on($paidAt)) {
            throw new RuntimeException(__('Locked: this date is in a closed period.'));
        }
    }

    /**
     * Record one payment, and say what became of it.
     *
     * Section 7, *Money the supplier keeps*, Soran, 2026-12-18. Before this, a
     * payment past what was owed went in whole and the ledger dropped whatever
     * did not fit — 297,100 of his left the till and the books with it. Now
     * nothing reaches the ledger that it cannot take: a supplier's extra is
     * asked about, and a customer's is refused, because a customer's change
     * goes back across the counter (Section 7, Refunds).
     *
     * @param  array<string, mixed>  $data
     */
    private function take(Model $payable, array $data, User $user): string
    {
        $amount = (int) $data['amount'];
        $direction = $data['direction'];
        $method = $data['payment_method'];
        $paidAt = Carbon::parse($data['paid_at']);
        $notes = $data['notes'] ?? null;

        $this->refuseAClosedDate($paidAt);

        if ($method === Payment::METHOD_CREDIT && ! ($payable instanceof Purchase && $direction === Payment::DIRECTION_OUT)) {
            throw new RuntimeException(__('Credit with the supplier only pays a purchase.'));
        }

        if ($payable instanceof Supplier) {
            return $this->moneyBack($payable, $amount, $direction, $user, $method, $paidAt, $notes);
        }

        if ($payable instanceof Purchase && $direction === Payment::DIRECTION_OUT) {
            return $this->payPurchase($payable, $amount, $user, $method, $paidAt, $notes, $data['the_rest'] ?? null);
        }

        if ($payable instanceof Sale && $direction === Payment::DIRECTION_IN) {
            $this->refuseMoreThanTheCustomerOwes($payable, $amount);
        }

        $this->payments->record(
            payable: $payable,
            amount: $amount,
            direction: $direction,
            user: $user,
            method: $method,
            paidAt: $paidAt,
            notes: $notes,
        );

        $account = $this->payments->settlingAccount($payable, $direction, $method);

        if ($account) {
            $this->ledger->post(
                account: $account,
                type: AccountTransaction::TYPE_PAYMENT,
                amount: -$amount,
                reference: $payable,
                user: $user,
                notes: $payable->document_no,
            );
        }

        return __('Payment recorded');
    }

    /**
     * Paying a supplier for a purchase — what it owes goes on it; anything past
     * that is the question Soran asked for: *"ئایا پارەگەی دەگەڕێتەوە یان لای
     * خۆی هەڵیگرتوە"* — does the money come back, or does the supplier keep it.
     */
    private function payPurchase(
        Purchase $purchase,
        int $amount,
        User $user,
        string $method,
        Carbon $paidAt,
        ?string $notes,
        ?string $theRest,
    ): string {
        // Purchase, then supplier: the order a purchase is made in.
        $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
        $supplier = Supplier::whereKey($locked->supplier_id)->lockForUpdate()->firstOrFail();
        $due = $locked->amountDue();

        // By hand — *"بە دەست"*. Paid out of what the supplier holds: up to
        // what the purchase owes or what is held, whichever is less, and not
        // posted, because the balance counted it when it left the till.
        if ($method === Payment::METHOD_CREDIT) {
            $held = SupplierCredit::held($supplier);

            if ($held <= 0) {
                throw new RuntimeException(__(':supplier is not holding any money of yours.', ['supplier' => $supplier->name]));
            }

            if ($amount > min(max(0, $due), $held)) {
                throw new RuntimeException(__('From the credit, :document can take at most :most — it owes :due and :supplier is holding :held.', [
                    'document' => $locked->document_no,
                    'most' => money(min(max(0, $due), $held)),
                    'due' => money(max(0, $due)),
                    'supplier' => $supplier->name,
                    'held' => money($held),
                ]));
            }

            $this->payments->record(
                payable: $locked,
                amount: $amount,
                direction: Payment::DIRECTION_OUT,
                user: $user,
                method: Payment::METHOD_CREDIT,
                paidAt: $paidAt,
                notes: $notes,
            );

            return __('Paid from the credit with :supplier', ['supplier' => $supplier->name]);
        }

        $onThePurchase = min($amount, max(0, $due));
        $rest = $amount - $onThePurchase;

        if ($rest > 0 && $theRest === null) {
            throw new RuntimeException(__(':document owes only :due. Say whether :supplier gives the rest back or keeps it.', [
                'document' => $locked->document_no,
                'due' => money(max(0, $due)),
                'supplier' => $supplier->name,
            ]));
        }

        if ($rest > 0 && $theRest === 'back' && $onThePurchase === 0) {
            throw new RuntimeException(__(':document owes nothing, so there is nothing to record.', [
                'document' => $locked->document_no,
            ]));
        }

        if ($onThePurchase > 0) {
            $this->payments->record(
                payable: $locked,
                amount: $onThePurchase,
                direction: Payment::DIRECTION_OUT,
                user: $user,
                method: $method,
                paidAt: $paidAt,
                notes: $notes,
            );

            $this->ledger->post(
                account: $supplier,
                type: AccountTransaction::TYPE_PAYMENT,
                amount: -$onThePurchase,
                reference: $locked,
                user: $user,
                notes: $locked->document_no,
            );
        }

        if ($rest > 0 && $theRest === 'keep') {
            $kept = __('Kept by the supplier from :document', ['document' => $locked->document_no]);

            $this->payments->recordOnAccount(
                supplier: $supplier,
                amount: $rest,
                direction: Payment::DIRECTION_OUT,
                user: $user,
                method: $method,
                paidAt: $paidAt,
                notes: Str::limit(filled($notes) ? $kept.' · '.$notes : $kept, 255, ''),
            );

            return __('Payment recorded. :supplier is holding :rest of yours.', [
                'supplier' => $supplier->name,
                'rest' => money($rest),
            ]);
        }

        return $rest > 0
            ? __('Recorded :paid on :document — the rest came back.', [
                'paid' => money($onThePurchase),
                'document' => $locked->document_no,
            ])
            : __('Payment recorded');
    }

    /** Money a supplier holding credit hands back — never more than they hold. */
    private function moneyBack(
        Supplier $payable,
        int $amount,
        string $direction,
        User $user,
        string $method,
        Carbon $paidAt,
        ?string $notes,
    ): string {
        if ($direction !== Payment::DIRECTION_IN) {
            throw new RuntimeException(__('Money paid to a supplier is paid on a purchase.'));
        }

        $supplier = Supplier::whereKey($payable->id)->lockForUpdate()->firstOrFail();
        $held = SupplierCredit::held($supplier);

        if ($amount > $held) {
            throw new RuntimeException($held > 0
                ? __(':supplier is holding only :held of yours.', ['supplier' => $supplier->name, 'held' => money($held)])
                : __(':supplier is not holding any money of yours.', ['supplier' => $supplier->name]));
        }

        $this->payments->recordOnAccount($supplier, $amount, Payment::DIRECTION_IN, $user, $method, $paidAt,
            filled($notes) ? $notes : __('Money back from the supplier'));

        return __('Payment recorded');
    }

    /**
     * A customer's ledger stops at zero (Section 7, Refunds), so money in past
     * what they owe was dropped where nobody would see it. Past the invoice,
     * it is change; past the account — a return on another invoice already
     * took part of it off — it is change too.
     */
    private function refuseMoreThanTheCustomerOwes(Sale $sale, int $amount): void
    {
        $locked = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
        $due = $locked->amountDue();

        if ($amount > $due) {
            throw new RuntimeException(__(':document owes only :due. Hand the rest back as change.', [
                'document' => $locked->document_no,
                'due' => money(max(0, $due)),
            ]));
        }

        $customer = Customer::whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();

        if ($amount > (int) $customer->balance) {
            throw new RuntimeException(__(':customer owes only :balance in all — a return on another invoice has already taken off the rest.', [
                'customer' => $customer->displayName(),
                'balance' => money((int) $customer->balance),
            ]));
        }
    }

    public function edit(Request $request, Payment $payment): View
    {
        $payable = $payment->payable;

        return view('payments.edit', [
            'lens' => $request->user()->lens(),
            'payment' => $payment,
            'payable' => $payable,
            'party' => $this->party($payable),
            'owed' => $this->payments->inDollars($payment) ? $this->owedInDollars($payable, $payment) : null,
            'backUrl' => $payable ? $this->documentUrl($payable) : route('payments.index'),
        ]);
    }

    /**
     * Correct a payment that was written down wrong.
     *
     * Section 8's shape, the one every other document already uses: reverse
     * what it did to the ledger, then post it again with the new figures,
     * inside one transaction. Not a difference — 20,000 corrected to 15,000 is
     * the whole 20,000 put back and a fresh 15,000 taken, so the balance ends
     * where it would have if the figure had been right the first time.
     *
     * The document it is against does not change. A payment pointed at a
     * different invoice is a different payment, and the screen does not offer
     * it — the same rule the stock adjustment follows about its product.
     */
    public function update(Request $request, Payment $payment): RedirectResponse
    {
        if ($this->payments->inDollars($payment)) {
            return $this->updateInDollars($request, $payment);
        }

        $lens = $request->user()->lens();

        $data = $request->validate([
            'amount' => ['required', new Amount($lens, min: 1)],
            'direction' => ['required', Rule::in([Payment::DIRECTION_IN, Payment::DIRECTION_OUT])],
            'payment_method' => ['required', Rule::in([...Payment::MONEY_METHODS, Payment::METHOD_CREDIT])],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        /*
         * Section 7, *Money the supplier keeps*: a payment from credit moves no
         * ledger and one in money does, so turning one into the other is not a
         * correction — it is a different payment. Neither is turning money on
         * account around: in and out there are what was kept and what came back.
         */
        if (($payment->payment_method === Payment::METHOD_CREDIT) !== ($data['payment_method'] === Payment::METHOD_CREDIT)) {
            return back()->withInput()->with('error', __('A payment from credit stays one, and a payment in money cannot become one. Delete it and record it again.'));
        }

        if (($payment->isOnAccount() || $payment->payment_method === Payment::METHOD_CREDIT)
            && $data['direction'] !== $payment->direction) {
            return back()->withInput()->with('error', __('This payment\'s direction cannot change. Delete it and record it again.'));
        }

        /*
         * ⚠️ Section 2b's untouched-field rule. An edit opened in dollars shows
         * 15,000 dinars as $11.36, and $11.36 back at 1,320 is 14,995. Somebody
         * correcting only the date would move the money by five dinars and post
         * a ledger reversal for it. The figure is only re-read when the box
         * itself was typed into.
         */
        $data['amount'] = MoneyInput::fromRequest($request, 'amount', $lens, $payment->amount);

        $paidAt = Carbon::parse($data['paid_at']);

        // Both dates: the day it was on and the day it is moving to. Taking a
        // payment out of a closed period is as much a change to closed books as
        // putting one into it.
        foreach ([$payment->paid_at, $paidAt] as $date) {
            if (books_closed_on($date)) {
                return back()->withInput()->with('error', __('Locked: this date is in a closed period.'));
            }
        }

        $payable = $payment->payable;

        if ($payable instanceof Supplier) {
            return $this->updateOnAccount($request, $payment, $payable, $data, $paidAt);
        }

        $before = ['amount' => $payment->amount, 'direction' => $payment->direction];

        try {
            DB::transaction(function () use ($payment, $payable, $data, $paidAt, $request, $before) {
                $this->correct($payment, $payable, $data, $paidAt, $request->user(), $before);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->route('payments.show', $payment)
            ->with('success', __('Payment saved'));
    }

    /**
     * Section 8's shape: off, exactly as a delete takes it off, and on again,
     * as recording it puts it on — then refused if the new figure is one the
     * payment screen would not have taken (Section 7, *Money the supplier
     * keeps*): past what the document owes, past what the customer owes in
     * all, or past the credit it is paid from.
     *
     * @param  array<string, mixed>  $data
     * @param  array{amount: int, direction: string}  $before
     */
    private function correct(Payment $payment, ?Model $payable, array $data, Carbon $paidAt, User $user, array $before): void
    {
        $supplier = $payment->payment_method === Payment::METHOD_CREDIT && $payable instanceof Purchase
            ? Supplier::whereKey($payable->supplier_id)->lockForUpdate()->firstOrFail()
            : null;
        $creditBefore = $supplier ? SupplierCredit::held($supplier) : 0;

        // Off, exactly as a delete would take it off.
        $was = $this->payments->settlingAccount($payable, $payment->direction, $payment->payment_method);

        if ($was) {
            $this->ledger->post(
                account: $was,
                type: AccountTransaction::TYPE_PAYMENT,
                amount: $payment->settled(),
                reference: $payable,
                user: $user,
                notes: __('Reversal of :document', ['document' => $payment->document_no]),
            );
        }

        $payment->forceFill([
            'amount' => (int) $data['amount'],
            'direction' => $data['direction'],
            'payment_method' => $data['payment_method'],
            'paid_at' => $paidAt,
            'notes' => $data['notes'] ?? null,
        ]);

        // Money back on a dollar purchase carries its dollars, at the
        // purchase's own rate — corrected with the dinars, never left behind.
        if ($payable instanceof Purchase && $payable->owedIn() !== null && $payment->direction === Payment::DIRECTION_IN) {
            $payment->forceFill([
                'foreign_amount' => $this->atItsRate($payable, (int) $payment->amount),
                'exchange_rate' => (int) $payable->exchange_rate,
            ]);
        }

        $payment->save();

        // And on again, as recording it would put it on.
        $now = $this->payments->settlingAccount($payable, $payment->direction, $payment->payment_method);

        $posted = null;

        if ($now) {
            $posted = $this->ledger->post(
                account: $now,
                type: AccountTransaction::TYPE_PAYMENT,
                amount: -1 * (int) $payment->amount,
                reference: $payable,
                user: $user,
                notes: $payable->document_no,
            );
        }

        // Only a payment that now does more than it did is asked: a date put
        // right on an old payment is never refused for what it already was.
        $grew = $payment->amount > $before['amount'] || $payment->direction !== $before['direction'];

        if (! $grew) {
            return;
        }

        // Money back on a dollar purchase is at most what it was overpaid by.
        if ($payable instanceof Purchase && $payable->owedIn() !== null
            && $payment->direction === Payment::DIRECTION_IN && $payable->fresh()->amountDue() > 0) {
            throw new RuntimeException(__(':document is overpaid by only :over.', [
                'document' => $payable->document_no,
                'over' => money(max(0, (int) $payment->amount - $payable->fresh()->amountDue())),
            ]));
        }

        $settles = ($payable instanceof Sale && $payment->direction === Payment::DIRECTION_IN)
            || ($payable instanceof Purchase && $payment->direction === Payment::DIRECTION_OUT);

        if ($settles && $payable->fresh()->amountDue() < 0) {
            throw new RuntimeException(__(':document owes less than that. Record anything past what it owes as a new payment, which asks what becomes of it.', [
                'document' => $payable->document_no,
            ]));
        }

        // A customer's ledger floors at zero: whatever it could not take would
        // be dropped, so it is refused instead.
        if ($posted !== null && $posted['unapplied'] > 0) {
            throw new RuntimeException(__(':customer owes only :balance in all — a return on another invoice has already taken off the rest.', [
                'customer' => $now->displayName(),
                'balance' => money((int) $payment->amount - $posted['unapplied']),
            ]));
        }

        if ($supplier) {
            SupplierCredit::refuseIfOverdrawn($supplier, $creditBefore);
        }
    }

    /**
     * Money on account corrected: what it did to the balance comes off and
     * goes on again, and the credit it made must still cover what has been
     * paid from it.
     *
     * @param  array<string, mixed>  $data
     */
    private function updateOnAccount(Request $request, Payment $payment, Supplier $payable, array $data, Carbon $paidAt): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $payment, $payable, $data, $paidAt) {
                $supplier = Supplier::whereKey($payable->id)->lockForUpdate()->firstOrFail();
                $before = SupplierCredit::held($supplier);

                $this->ledger->reverseDocument($supplier, $payment, $request->user(),
                    __('Reversal of :document', ['document' => $payment->document_no]));

                $payment->forceFill([
                    'amount' => (int) $data['amount'],
                    'payment_method' => $data['payment_method'],
                    'paid_at' => $paidAt,
                    'notes' => $data['notes'] ?? null,
                ])->save();

                $this->payments->postOnAccount($payment, $supplier, $request->user());

                SupplierCredit::refuseIfOverdrawn($supplier, $before);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->route('payments.show', $payment)
            ->with('success', __('Payment saved'));
    }

    /**
     * A payment on a purchase owed in dollars — Section 6, Soran, 2026-11-02:
     * *"when i pay, then the system should keep the dinars against the
     * dollars"*. Typed in dollars, at the rate of the day; the dinars that
     * left are those dollars at that rate, and the supplier's account moves by
     * the dinars of the purchase they settled. The rest is the payment's rate
     * difference, which the profit report carries.
     */
    private function storeInDollars(Request $request, Purchase $purchase): RedirectResponse
    {
        $currency = $purchase->owedIn();
        $data = $request->validate($this->dollarRules($currency));
        $foreign = (int) Money::readAt($data['foreign_amount'], $currency->decimals);

        try {
            DB::transaction(function () use ($purchase, $data, $foreign, $request) {
                $this->refuseAClosedDate(Carbon::parse($data['paid_at']));

                // Locked, so two people paying the last dollar at once cannot
                // both close it.
                $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
                $split = $this->split($locked, $foreign, (int) $data['exchange_rate']);

                $this->payments->record(
                    payable: $locked,
                    amount: $split['amount'],
                    // Money back from the supplier goes through a purchase
                    // return — on a dollar purchase a payment is money out.
                    direction: Payment::DIRECTION_OUT,
                    user: $request->user(),
                    method: $data['payment_method'],
                    paidAt: Carbon::parse($data['paid_at']),
                    notes: $data['notes'] ?? null,
                    foreignAmount: $foreign,
                    exchangeRate: (int) $data['exchange_rate'],
                    rateDifference: $split['difference'],
                );

                $this->payments->bringTheLedgerTo($locked, $request->user(), $locked->document_no);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->to($this->documentUrl($purchase))
            ->with('success', __('Payment recorded'));
    }

    /**
     * Money back on a dollar purchase that has been paid past what it owes —
     * Section 7, *Money the supplier keeps*.
     *
     * His PUR-00059: a 697,000 return against it left it 297,100 overpaid, a
     * payment elsewhere ran past zero, and the ledger dropped the 297,100. The
     * supplier handed it back, and this is where that is written: money in,
     * on the purchase, in dinars and settled at the purchase's own rate, so
     * the dollars come back to nothing as well. At most what it is overpaid
     * by. Like all money in on a purchase it moves the till, not the ledger
     * (PaymentService::settlingAccount) — the ledger never had it.
     */
    private function moneyBackOnADollarPurchase(Request $request, Purchase $purchase): RedirectResponse
    {
        $lens = $request->user()->lens();

        $data = $request->validate([
            'amount' => ['required', new Amount($lens, min: 1)],
            'payment_method' => ['required', Rule::in(Payment::MONEY_METHODS)],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = (int) MoneyInput::fromRequest($request, 'amount', $lens);

        try {
            DB::transaction(function () use ($purchase, $data, $amount, $request) {
                $this->refuseAClosedDate(Carbon::parse($data['paid_at']));

                $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
                $over = -$locked->amountDue();

                if ($amount > $over) {
                    throw new RuntimeException($over > 0
                        ? __(':document is overpaid by only :over.', ['document' => $locked->document_no, 'over' => money($over)])
                        : __('Money back from the supplier goes through a purchase return — :document is not overpaid.', ['document' => $locked->document_no]));
                }

                $this->payments->record(
                    payable: $locked,
                    amount: $amount,
                    direction: Payment::DIRECTION_IN,
                    user: $request->user(),
                    method: $data['payment_method'],
                    paidAt: Carbon::parse($data['paid_at']),
                    notes: $data['notes'] ?? null,
                    // ⚠️ Its dollars too: a dollar purchase counts what came
                    // back by foreign_amount, and a row without one would
                    // leave the purchase overpaid in dollars for ever.
                    foreignAmount: $this->atItsRate($locked, $amount),
                    exchangeRate: (int) $locked->exchange_rate,
                );
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->to($this->documentUrl($purchase))
            ->with('success', __('Payment recorded'));
    }

    /** Dinars as the dollars they are at the purchase's own rate, in minor units. */
    private function atItsRate(Purchase $purchase, int $dinars): int
    {
        return (int) round($dinars * $purchase->owedIn()->minorPerMajor() / max(1, (int) $purchase->exchange_rate));
    }

    /**
     * Correct a dollar payment: put back the dinars it settled, and settle
     * again by the same rule, as if the others were all there were.
     */
    private function updateInDollars(Request $request, Payment $payment): RedirectResponse
    {
        /** @var Purchase $purchase */
        $purchase = $payment->payable;
        $currency = $purchase->owedIn();
        $data = $request->validate($this->dollarRules($currency));
        $foreign = (int) Money::readAt($data['foreign_amount'], $currency->decimals);
        $paidAt = Carbon::parse($data['paid_at']);

        foreach ([$payment->paid_at, $paidAt] as $date) {
            if (books_closed_on($date)) {
                return back()->withInput()->with('error', __('Locked: this date is in a closed period.'));
            }
        }

        try {
            DB::transaction(function () use ($payment, $purchase, $data, $foreign, $paidAt, $request) {
                $locked = Purchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

                $split = $this->split($locked, $foreign, (int) $data['exchange_rate'], $payment);

                $payment->forceFill([
                    'amount' => $split['amount'],
                    'foreign_amount' => $foreign,
                    'exchange_rate' => (int) $data['exchange_rate'],
                    'rate_difference' => $split['difference'],
                    'payment_method' => $data['payment_method'],
                    'paid_at' => $paidAt,
                    'notes' => $data['notes'] ?? null,
                ])->save();

                $this->payments->bringTheLedgerTo($locked, $request->user(), $payment->document_no);
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()
            ->route('payments.show', $payment)
            ->with('success', __('Payment saved'));
    }

    /** @return array{amount: int, settled: int, difference: int} */
    private function split(Purchase $purchase, int $foreign, int $rate, ?Payment $except = null): array
    {
        $split = $purchase->settle($foreign, $rate, $except);

        // A payment is at least one dinar — a cent at a rate of one is nothing.
        if ($split['amount'] < 1) {
            throw new RuntimeException(__('That comes to less than 1 :code.', ['code' => Money::base()->code]));
        }

        return $split;
    }

    /** @return array<string, array<int, mixed>> */
    private function dollarRules(Currency $currency): array
    {
        return [
            'foreign_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,'.$currency->decimals],
            'exchange_rate' => ['required', 'integer', 'min:1'],
            'payment_method' => ['required', 'in:cash,bank,transfer'],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * What a payment screen needs to take dollars: what is owed in them, and
     * the two rates — the purchase's own, and today's, which the box starts at.
     *
     * @return array<string, mixed>|null
     */
    private function owedInDollars(?Model $payable, ?Payment $except = null): ?array
    {
        if (! $payable instanceof Purchase || ($currency = $payable->owedIn()) === null) {
            return null;
        }

        return [
            'currency' => $currency,
            'total' => $payable->foreign_total,
            'paid' => $payable->foreignPaid($except),
            'returned' => $payable->foreignCredited(),
            'due' => (int) $payable->foreignDue($except),
            // The dinars the closing payment settles — what the box's sum
            // shows when the dollars typed reach what is owed.
            'dueInDinars' => $payable->amountDue($except),
            'purchaseRate' => (int) $payable->exchange_rate,
            'todaysRate' => max(1, (int) round($currency->rate / Money::RATE_SCALE)),
        ];
    }

    /** The customer or supplier the document belongs to, or null. */
    private function party(?Model $payable): ?Model
    {
        return match (true) {
            $payable instanceof Sale, $payable instanceof SaleReturn => $payable->customer,
            $payable instanceof Purchase, $payable instanceof PurchaseReturn => $payable->supplier,
            // Money on account — the supplier is the party and the payable both.
            $payable instanceof Supplier => $payable,
            default => null,
        };
    }

    /**
     * What the supplier is holding for the shop, where the screen can use it:
     * a purchase in dinars can be paid from it, and money back on account
     * cannot be more than it. Null everywhere else.
     */
    private function creditHeld(?Model $payable): ?int
    {
        return match (true) {
            $payable instanceof Purchase && $payable->owedIn() === null => SupplierCredit::held($payable->supplier),
            $payable instanceof Supplier => SupplierCredit::held($payable),
            default => null,
        };
    }

    /**
     * Section 8b: a delete is a reversal plus a hidden record, never a way to
     * skip the reversal. A payment that settled a debt put money against it;
     * removing the payment puts the debt back.
     */
    public function destroy(Request $request, Payment $payment): RedirectResponse
    {
        if (books_closed_on($payment->paid_at)) {
            return back()->with('error', __('Locked: this date is in a closed period.'));
        }

        $payable = $payment->payable;

        // The reversal is PaymentService::remove(), shared with a receipt
        // deleted whole (Section 9, 2026-12-02): one way to undo a payment.
        DB::transaction(fn () => $this->payments->remove($payment, $request->user()));

        // The payment's own page has just stopped existing. The document it
        // was against is the natural place to land, and the reader's own
        // previous page beats it when they came from somewhere else.
        return redirect()
            ->to(after_delete(
                route('payments.show', $payment),
                $payable ? $this->documentUrl($payable) : route('payments.index'),
            ))
            ->with('success', __('Payment deleted'));
    }

    private function resolvePayable(string $type, int $id): Model
    {
        return match ($type) {
            'sale' => Sale::with('customer')->findOrFail($id),
            'purchase' => Purchase::with('supplier')->findOrFail($id),
            'sale_return' => SaleReturn::with('customer')->findOrFail($id),
            'purchase_return' => PurchaseReturn::with('supplier')->findOrFail($id),
            'supplier' => Supplier::findOrFail($id),
            default => throw new RuntimeException(__('Unknown document type.')),
        };
    }

    /**
     * What this payment is for, in the interface's own words rather than the
     * schema's — the totals and the sensible default direction.
     *
     * ⚠️ `returned` is here so the three figures ADD UP on the screen. Without
     * it a shopkeeper sees a 180,000 total, nothing paid, and 135,000 still due
     * — three true numbers that look like a mistake.
     *
     * @return array{party: string, total: int, paid: int, returned: int, due: int, direction: string, hint: string}
     */
    private function describe(Model $payable): array
    {
        return match (true) {
            $payable instanceof Sale => [
                'party' => $payable->customer->displayName(),
                'total' => $payable->total_amount,
                'paid' => $payable->amountPaid(),
                'returned' => $payable->creditedByReturns(),
                'due' => $payable->amountDue(),
                'direction' => Payment::DIRECTION_IN,
                'hint' => __('The customer is paying you, so the money comes in.'),
            ],
            $payable instanceof Purchase => [
                'party' => $payable->supplier->name,
                'total' => $payable->grand_total,
                'paid' => $payable->amountPaid(),
                'returned' => $payable->creditedByReturns(),
                'due' => $payable->amountDue(),
                // Money leaving the till.
                'direction' => Payment::DIRECTION_OUT,
                'hint' => __('Paying the supplier is money leaving the till, and reduces what you owe them.'),
            ],
            $payable instanceof SaleReturn => [
                'party' => $payable->customer->displayName(),
                'total' => $payable->total_amount,
                'paid' => 0,
                // Nothing is ever returned against a return.
                'returned' => 0,
                'due' => 0,
                'direction' => Payment::DIRECTION_OUT,
                'hint' => __('A cash refund is money leaving the till.'),
            ],
            $payable instanceof Supplier => [
                'party' => $payable->name,
                'total' => 0,
                'paid' => 0,
                'returned' => 0,
                'due' => 0,
                'direction' => Payment::DIRECTION_IN,
                'hint' => __('Money the supplier was holding for you, handed back.'),
            ],
            default => [
                'party' => $payable->supplier->name,
                'total' => $payable->total_amount,
                'paid' => 0,
                'returned' => 0,
                'due' => 0,
                'direction' => Payment::DIRECTION_IN,
                'hint' => __('Cash back from the supplier comes into the till.'),
            ],
        };
    }

    private function documentUrl(Model $payable): string
    {
        return match (true) {
            $payable instanceof Sale => route('sales.show', $payable),
            $payable instanceof Purchase => route('purchases.show', $payable),
            $payable instanceof SaleReturn => route('sale-returns.show', $payable),
            $payable instanceof Supplier => route('suppliers.show', $payable),
            default => route('purchase-returns.show', $payable),
        };
    }
}
