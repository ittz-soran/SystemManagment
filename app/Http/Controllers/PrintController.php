<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Swap;
use App\Services\LabelService;
use App\Services\SetupProgress;
use App\Support\GovernmentInvoice;
use App\Support\InvoiceOptions;
use App\Support\ReceiptPaper;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Section 9b: printable invoices on a separate minimal layout — no sidebar, no
 * buttons, black on white, logo and shop info from Settings.
 */
class PrintController extends Controller
{
    public function sale(Request $request, Sale $sale, SetupProgress $setup): View
    {
        // The last step of the setup checklist, and the only one that cannot be
        // read from the shop's own data: printing leaves no trace of its own.
        // Written at most once, ever, and only from the page that does it.
        $setup->recordPrinted();

        $sale->load('customer', 'user', 'items.product');

        /*
         * Printing the moment the sale was saved — Section 9b, 2026-12-19. The
         * page opens the print window itself and, when printing ends, goes
         * back to the sale: to an address worked out here, never read from
         * the query. The "Sale saved" that brought the cashier here is kept
         * for that page, where it is read.
         */
        $printing = [
            'autoprint' => $request->boolean('autoprint'),
            'back' => route('sales.show', $sale),
        ];

        if ($printing['autoprint']) {
            $request->session()->reflash();
        }

        /*
         * Which paper — Section 9b, *A sale's receipt on an 80mm roll*, Soran,
         * 2026-12-19: the shop's, unless this print asked for the other.
         *
         * A government customer's invoice is A5, laid out as Soran's legal
         * invoice book — PROJECT_DOC Section 9, 2026-10-20 — whatever the
         * shop's paper is. `?paper=a4` or `?paper=roll` prints the ordinary
         * one instead, for the day somebody asks for it.
         */
        $asked = in_array($request->query('paper'), ReceiptPaper::ALL, true) ? $request->query('paper') : null;

        if ($asked !== null || ! $sale->customer->isGovernment()) {
            return ($asked ?? ReceiptPaper::shops()) === ReceiptPaper::ROLL
                ? view('print.sale-roll', ['sale' => $sale, ...$printing,
                    // The number as bars, so a scanner finds the sale again
                    // for a return. Sized as the repair ticket's.
                    'barcode' => app(LabelService::class)->svg($sale->document_no, 60, 12)])
                : view('print.sale', ['sale' => $sale, ...$printing]);
        }

        /*
         * Written on the shop's own paper when it has uploaded one — Soran,
         * 2026-10-20: *"please use this without change any thing"* — and on
         * the drawn page when it has not.
         */
        $paper = BrandingController::paperUrl();

        return $paper
            ? view('print.sale-government-paper', [
                'sale' => $sale,
                'paper' => $paper,
                'fill' => GovernmentInvoice::present(GovernmentInvoice::fill($sale), InvoiceOptions::current()),
                ...$printing,
            ])
            : view('print.sale-government', ['sale' => $sale, 'inWords' => GovernmentInvoice::words($sale->total_amount), ...$printing]);
    }

    public function purchase(Purchase $purchase): View
    {
        return view('print.purchase', [
            'purchase' => $purchase->load('supplier', 'user', 'items.product'),
        ]);
    }

    public function saleReturn(SaleReturn $saleReturn): View
    {
        return view('print.sale-return', [
            'return' => $saleReturn->load('sale', 'customer', 'user', 'items.product'),
        ]);
    }

    public function purchaseReturn(PurchaseReturn $purchaseReturn): View
    {
        return view('print.purchase-return', [
            'return' => $purchaseReturn->load('purchase', 'supplier', 'user', 'items.product'),
        ]);
    }

    /**
     * ⚠️ A swap prints as a one-line document, because a swap IS one line —
     * one product, handed over again. It is on paper for the same reason the
     * two returns are: the customer may be given it, and a shop that can hand
     * over a printed SRT but not a printed SWP looks like a shop that is not
     * sure a swap is a real document.
     */
    public function swap(Swap $swap): View
    {
        return view('print.swap', [
            'swap' => $swap->load('sale.customer', 'product', 'user', 'purchaseReturn.purchase.supplier'),
        ]);
    }
}
