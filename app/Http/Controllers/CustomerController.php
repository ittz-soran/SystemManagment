<?php

namespace App\Http\Controllers;

use App\Models\AccountTransaction;
use App\Models\Customer;
use App\Services\ReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        // Two lists — Soran, 2026-10-20: government departments apart from
        // everybody else. The Cash Customer heads the ordinary one, as before.
        $type = $request->input('type') === Customer::GOVERNMENT ? Customer::GOVERNMENT : Customer::NORMAL;

        $customers = Customer::query()
            ->where('type', $type)
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->input('search').'%'))
            // The Cash Customer sits first; it is the one Soran reaches for most.
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->paginate($request->user()->items_per_page)
            ->withQueryString();

        return view('customers.index', [
            // Section 2b — the currency this reader wants these figures in.
            'lens' => $request->user()->lens(),
            'customers' => $customers,
            'type' => $type,
            'counts' => Customer::query()->selectRaw('type, COUNT(*) as aggregate')->groupBy('type')->pluck('aggregate', 'type'),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $customer = Customer::create($this->rules($request));

        // The cart screens add somebody without leaving the cart, and a redirect
        // would take twenty-five scanned lines with it. Asked for JSON, answered
        // in JSON; the page itself still gets its redirect.
        if ($request->expectsJson()) {
            return response()->json(['id' => $customer->id, 'name' => $customer->name], 201);
        }

        return back()->with('success', __('Customer saved'));
    }

    public function show(Customer $customer, Request $request, ReceiptService $receipts): View
    {
        return view('customers.show', [
            // Section 2b — the currency this reader wants these figures in.
            'lens' => $request->user()->lens(),
            'customer' => $customer,
            // Section 9, Soran 2026-12-02: what each document still owes,
            // above the statement, and one payment over several of them.
            'open' => $open = $receipts->open($customer),
            'notOnADocument' => $receipts->notOnADocument($customer, $open),
            'payUrl' => $request->user()->can('payments.create') && $open->where('takes', true)->isNotEmpty()
                ? route('customers.receipts.create', $customer)
                : null,
            'transactions' => AccountTransaction::with('reference')
                ->where('accountable_type', 'customer')
                ->where('accountable_id', $customer->id)
                ->orderByDesc('id')
                ->paginate($request->user()->items_per_page),
        ]);
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        // Section 4: the Cash Customer cannot be renamed.
        if ($customer->is_system) {
            return back()->with('error', __('The Cash Customer cannot be renamed.'));
        }

        $customer->update($this->rules($request));

        return back()->with('success', __('Customer saved'));
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        if ($customer->is_system) {
            return back()->with('error', __('The Cash Customer cannot be deleted.'));
        }

        if ($customer->sales()->exists()) {
            $customer->update(['is_active' => false]);

            return back()->with('success', __('This customer has sales, so they were deactivated instead of deleted.'));
        }

        $customer->delete();

        return back()->with('success', __('Customer deleted'));
    }

    /** @return array<string, mixed> */
    private function rules(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
            // Left out, it is not touched: the cart's quick add sends no type,
            // and a new customer from there is an ordinary one.
            'type' => ['sometimes', Rule::in(Customer::TYPES)],
        ]);
    }
}
