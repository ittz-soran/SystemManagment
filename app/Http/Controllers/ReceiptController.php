<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Supplier;
use App\Rules\Amount;
use App\Services\ReceiptService;
use App\Support\Money;
use App\Support\MoneyInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use RuntimeException;

/**
 * One payment over several invoices or purchases — PROJECT_DOC Section 9,
 * Soran, 2026-12-02. The rules are ReceiptService's; this turns a form into
 * base-currency figures and back.
 */
class ReceiptController extends Controller
{
    public function __construct(private ReceiptService $receipts) {}

    public function createForCustomer(Request $request, Customer $customer): View|RedirectResponse
    {
        return $this->form($request, $customer);
    }

    public function createForSupplier(Request $request, Supplier $supplier): View|RedirectResponse
    {
        return $this->form($request, $supplier);
    }

    public function storeForCustomer(Request $request, Customer $customer): RedirectResponse
    {
        return $this->store($request, $customer);
    }

    public function storeForSupplier(Request $request, Supplier $supplier): RedirectResponse
    {
        return $this->store($request, $supplier);
    }

    public function show(Request $request, string $receipt): View
    {
        return view('receipts.show', [
            'lens' => $request->user()->lens(),
            'receipt' => $this->found($receipt),
        ]);
    }

    /** The paper — in the shop's own money, as everything printed is (Section 2b). */
    public function print(string $receipt): View
    {
        return view('print.receipt', ['receipt' => $this->found($receipt)]);
    }

    public function destroy(Request $request, string $receipt): RedirectResponse
    {
        $found = $this->found($receipt);

        try {
            DB::transaction(fn () => $this->receipts->remove($found->number, $request->user()));
        } catch (RuntimeException $e) {
            return back()->with('error', problem($e));
        }

        return redirect()
            ->to(after_delete(route('receipts.show', $found->number), $this->partyUrl($found->party)))
            ->with('success', __('Receipt deleted'));
    }

    private function form(Request $request, Customer|Supplier $party): View|RedirectResponse
    {
        $open = $this->receipts->open($party);

        if ($open->where('takes', true)->isEmpty()) {
            return redirect()->to($this->partyUrl($party))
                ->with('info', __('Nothing is owed that this can pay.'));
        }

        return view('receipts.create', [
            'lens' => $request->user()->lens(),
            'party' => $party,
            'customer' => $party instanceof Customer,
            'open' => $open,
            'notOnADocument' => $this->receipts->notOnADocument($party, $open),
            'action' => $party instanceof Customer
                ? route('customers.receipts.store', $party)
                : route('suppliers.receipts.store', $party),
            'backUrl' => $this->partyUrl($party),
        ]);
    }

    private function store(Request $request, Customer|Supplier $party): RedirectResponse
    {
        $lens = $request->user()->lens();

        $data = $request->validate([
            'amount' => ['required', new Amount($lens, min: 1)],
            'shares' => ['nullable', 'array'],
            'shares.*' => ['nullable', new Amount($lens, min: 0)],
            'payment_method' => ['required', 'in:cash,bank,transfer'],
            'paid_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $receiptNo = DB::transaction(function () use ($request, $party, $lens, $data) {
                $shares = $this->shares($request, $party, $lens);

                return $this->receipts->record(
                    party: $party,
                    shares: $shares,
                    user: $request->user(),
                    method: $data['payment_method'],
                    paidAt: Carbon::parse($data['paid_at']),
                    notes: $data['notes'] ?? null,
                );
            });
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', problem($e));
        }

        return redirect()->route('receipts.show', $receiptNo)->with('success', __('Payment recorded'));
    }

    /**
     * What each document takes, in base units, from what was typed.
     *
     * ⚠️ The boxes must add up to the amount AS TYPED — in the reader's own
     * currency. Converted first, three dollar boxes could round to dinars that
     * miss the converted amount by one, and a correct form would be refused.
     * And a box holding everything a document owes settles it exactly: in
     * dollars, "all of it" converted back is a few dinars off, which would
     * leave an invoice owing 3.
     *
     * @return array<int, int>
     */
    private function shares(Request $request, Customer|Supplier $party, $lens): array
    {
        $currency = $lens ?? Money::base();
        $converts = $currency->code !== Money::base()->code;
        $inBox = fn (int $base): int => $converts ? Money::fromBase($base, $currency) : $base;

        $open = $this->receipts->open($party);
        $amount = (int) Money::readAt($request->input('amount'), $currency->decimals);

        // Section 7: a balance never goes below zero, so more than the
        // documents owe is refused — said in the currency it was typed in.
        $owed = (int) $open->where('takes', true)->sum(fn (object $line) => $inBox($line->due));

        if ($amount > $owed) {
            throw new RuntimeException(__('That is more than is owed on these documents: :owed.', [
                'owed' => Money::writeAt($owed, $currency->decimals).' '.$currency->mark(),
            ]));
        }

        $typed = collect($request->input('shares', []))
            ->map(fn ($value) => Money::readAt($value, $currency->decimals) ?? 0)
            ->filter(fn (int $minor) => $minor !== 0);

        // No boxes at all: oldest first, the same rule the form fills by.
        if ($typed->isEmpty()) {
            return $this->receipts->split($open, MoneyInput::fromRequest($request, 'amount', $lens));
        }

        if ($typed->sum() !== $amount) {
            throw new RuntimeException(__('The documents add up to :sum, not :amount.', [
                'sum' => Money::writeAt($typed->sum(), $currency->decimals).' '.$currency->mark(),
                'amount' => Money::writeAt((int) $amount, $currency->decimals).' '.$currency->mark(),
            ]));
        }

        if (! $converts) {
            return $typed->all();
        }

        $due = $open->mapWithKeys(fn (object $line) => [$line->document->id => $line->due]);

        return $typed->map(function (int $minor, $id) use ($due, $currency, $inBox) {
            $whole = $due->get((int) $id);

            return $whole !== null && $minor === $inBox($whole)
                ? $whole
                : Money::toBase($minor, $currency);
        })->all();
    }

    private function found(string $receipt): object
    {
        return $this->receipts->find($receipt) ?? abort(404);
    }

    private function partyUrl(Customer|Supplier|null $party): string
    {
        return match (true) {
            $party instanceof Customer => route('customers.show', $party),
            $party instanceof Supplier => route('suppliers.show', $party),
            default => route('payments.index'),
        };
    }
}
