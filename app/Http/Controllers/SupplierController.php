<?php

namespace App\Http\Controllers;

use App\Models\AccountTransaction;
use App\Models\Supplier;
use App\Services\ReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SupplierController extends Controller
{
    public function index(Request $request): View
    {
        // Section 9: someone who walked in once to sell their old console is
        // recorded so what they are owed is tracked like anyone else's, but
        // they are not a supplier the shop deals with. Two hundred of them
        // would bury the six that are. They have their own screen, under
        // Second-hand.
        $suppliers = Supplier::companies()
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->input('search').'%'))
            ->orderBy('name')
            ->paginate($request->user()->items_per_page)
            ->withQueryString();

        return view('suppliers.index', [
            // Section 2b — the currency this reader wants these figures in.
            'lens' => $request->user()->lens(),
            'suppliers' => $suppliers,
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $supplier = Supplier::create($this->rules($request));

        // The cart screens add somebody without leaving the cart, and a redirect
        // would take twenty-five scanned lines with it. Asked for JSON, answered
        // in JSON; the page itself still gets its redirect.
        if ($request->expectsJson()) {
            return response()->json(['id' => $supplier->id, 'name' => $supplier->name], 201);
        }

        return back()->with('success', __('Supplier saved'));
    }

    public function show(Supplier $supplier, Request $request, ReceiptService $receipts): View
    {
        // Section 9: a balance statement, read from the ledger rather than the
        // cached balance column.
        return view('suppliers.show', [
            // Section 2b — the currency this reader wants these figures in.
            'lens' => $request->user()->lens(),
            'supplier' => $supplier,
            // Section 9, Soran 2026-12-02: what each document still owes,
            // above the statement, and one payment over several of them.
            'open' => $open = $receipts->open($supplier),
            'notOnADocument' => $receipts->notOnADocument($supplier, $open),
            // Section 7, *Money the supplier keeps*: what they are holding for
            // the shop, and whether this reader may take it back.
            'held' => $held = $receipts->held($supplier),
            'moneyBackUrl' => $held > 0 && $request->user()->can('payments.create')
                ? route('payments.create', ['payable_type' => 'supplier', 'payable_id' => $supplier->id])
                : null,
            'payUrl' => $request->user()->can('payments.create') && $open->where('takes', true)->isNotEmpty()
                ? route('suppliers.receipts.create', $supplier)
                : null,
            'transactions' => AccountTransaction::with('reference')
                ->where('accountable_type', 'supplier')
                ->where('accountable_id', $supplier->id)
                ->orderByDesc('id')
                ->paginate($request->user()->items_per_page),
        ]);
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $supplier->update($this->rules($request));

        return back()->with('success', __('Supplier saved'));
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        // Section 5: suppliers with history are deactivated, never deleted.
        if ($supplier->purchases()->exists()) {
            $supplier->update(['is_active' => false]);

            return back()->with('success', __('This supplier has purchases, so it was deactivated instead of deleted.'));
        }

        $supplier->delete();

        return back()->with('success', __('Supplier deleted'));
    }

    /** @return array<string, mixed> */
    private function rules(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
