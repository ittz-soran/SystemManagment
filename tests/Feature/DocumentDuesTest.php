<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\PurchaseReturnService;
use App\Services\PurchaseService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Support\DocumentDues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a list of documents owes, worked out in bulk — PROJECT_DOC Section 8b,
 * 2026-12-18. Found by the review before selling: six months of trading made
 * Sales history 11,752 queries and the printed sales report 27,021.
 *
 * ⚠️ DocumentDues is a second way of working out the most delicate figure in
 * the system, so the first half of this file holds it to the first: every case
 * that has ever been wrong, and the bulk figure must equal the document's own,
 * term by term. The second half holds the reason it exists — the pages stop
 * asking once per document.
 */
class DocumentDuesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Supplier $supplier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->customer = Customer::create(['name' => 'Aso Kara']);
        $this->supplier = Supplier::create(['name' => 'Bazaar Mobile']);
        $this->product = Product::create([
            'name' => 'Cable', 'sku' => 'CB1',
            'category_id' => Category::create(['name' => 'Cables'])->id,
            'unit' => 'pcs', 'purchase_price' => 1_000, 'sale_price' => 5_000, 'quantity' => 0,
        ]);

        $this->buy(units: 200, paid: 200_000);
    }

    private function buy(int $units, int $paid = 0, int $price = 1_000): Purchase
    {
        return app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => $units, 'unit_price' => $price]],
            user: $this->admin, purchaseDate: now(), amountPaid: $paid,
        );
    }

    private function sell(int $units, int $paid = 0, ?Customer $to = null): Sale
    {
        return app(SaleService::class)->create(
            customer: $to ?? $this->customer,
            lines: [['product_id' => $this->product->id, 'quantity' => $units, 'unit_price' => 5_000]],
            user: $this->admin, saleDate: now(), amountPaid: $paid,
        );
    }

    private function pay(Sale|Purchase $document, int $amount, string $direction): Payment
    {
        return DB::transaction(fn () => app(PaymentService::class)->record(
            payable: $document, amount: $amount, direction: $direction, user: $this->admin,
        ));
    }

    /**
     * Every case that has been wrong before, in one shop.
     *
     * @return array{sales: list<Sale>, purchases: list<Purchase>}
     */
    private function everyKindOfDocument(): array
    {
        $returns = app(SaleReturnService::class);
        $line = fn (Sale $sale) => [['sale_item_id' => $sale->items()->firstOrFail()->id, 'quantity' => 1]];

        $unpaid = $this->sell(2);
        $partly = $this->sell(3, paid: 4_000);
        $paidUp = $this->sell(1, paid: 5_000);

        // Change handed back across the counter: money OUT on a sale.
        $change = $this->sell(2, paid: 10_000);
        $this->pay($change, 3_000, Payment::DIRECTION_OUT);

        // A return credited to what the customer owes.
        $credited = $this->sell(4);
        $returns->create($credited, $line($credited), $this->admin, now());

        // ⚠️ A return on an invoice paid in full, by somebody who owes nothing
        // else: the money goes back in cash, so the ledger applies NO credit.
        // The return's total would be the wrong figure — the INV-00027 bug.
        $walkIn = Customer::create(['name' => 'Hawre']);
        $refunded = $this->sell(2, paid: 10_000, to: $walkIn);
        $returns->create($refunded, $line($refunded), $this->admin, now());

        // A return made and deleted again.
        $undone = $this->sell(3);
        $returns->delete($returns->create($undone, $line($undone), $this->admin, now()), $this->admin);

        // A payment made and deleted again.
        $unpaidAgain = $this->sell(2);
        $payment = $this->pay($unpaidAgain, 6_000, Payment::DIRECTION_IN);
        DB::transaction(fn () => app(PaymentService::class)->remove($payment, $this->admin));

        // Purchases: unpaid, part paid, returned, returned and undone.
        $owed = $this->buy(units: 10);
        $part = $this->buy(units: 10, paid: 4_000);
        $sentBack = $this->buy(units: 10);
        app(PurchaseReturnService::class)->create($sentBack,
            [['purchase_item_id' => $sentBack->items()->firstOrFail()->id, 'quantity' => 3]], $this->admin, now());
        $sentAndUndone = $this->buy(units: 10);
        $purchaseReturns = app(PurchaseReturnService::class);
        $purchaseReturns->delete($purchaseReturns->create($sentAndUndone,
            [['purchase_item_id' => $sentAndUndone->items()->firstOrFail()->id, 'quantity' => 2]], $this->admin, now()), $this->admin);

        // ⚠️ A dollar purchase paid at another rate: what a payment SETTLED is
        // not what left the till (Section 6), and paid is the settled figure.
        $dollars = app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 5_840,
                'entered_amount' => 400, 'entered_currency' => 'USD']],
            user: $this->admin, purchaseDate: now(), amountPaid: 0, exchangeRate: 1_460,
        );
        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'purchase', 'payable_id' => $dollars->id,
            'foreign_amount' => '10', 'exchange_rate' => 1_500,
            'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionMissing('error');

        return [
            'sales' => [$unpaid, $partly, $paidUp, $change, $credited, $refunded, $undone, $unpaidAgain],
            'purchases' => [$owed, $part, $sentBack, $sentAndUndone, $dollars],
        ];
    }

    public function test_the_bulk_figures_equal_each_documents_own(): void
    {
        $this->everyKindOfDocument();

        foreach ([Sale::class, Purchase::class] as $class) {
            $listed = $class::query()->orderBy('id')->get();
            DocumentDues::load($listed);
            $due = DocumentDues::dueFor($class::query());

            foreach ($listed as $document) {
                $own = $class::findOrFail($document->id);

                $this->assertSame($own->amountPaid(), $document->amountPaid(), "{$document->document_no}: paid");
                $this->assertSame($own->creditedByReturns(), $document->creditedByReturns(), "{$document->document_no}: returned");
                $this->assertSame($own->amountDue(), $document->amountDue(), "{$document->document_no}: due");
                $this->assertSame($own->amountDue(), $due[$document->id], "{$document->document_no}: due, not loaded");
            }
        }
    }

    /**
     * The test above proves nothing if the shop it builds never had the cases
     * in it. Each one is checked to be there, so a change to the services
     * cannot quietly turn it into a test of unpaid invoices.
     */
    public function test_the_shop_really_has_every_case(): void
    {
        $documents = $this->everyKindOfDocument();
        [, $partly, , $change, $credited, $refunded, $undone, $unpaidAgain] = $documents['sales'];
        [, , $sentBack, $sentAndUndone, $dollars] = $documents['purchases'];

        $this->assertSame(4_000, $partly->fresh()->amountPaid());
        $this->assertSame(7_000, $change->fresh()->amountPaid(), 'change handed back');
        $this->assertSame(5_000, $credited->fresh()->creditedByReturns(), 'credited to the balance');
        $this->assertSame(0, $refunded->fresh()->creditedByReturns(), 'paid back in cash, so nothing credited');
        $this->assertGreaterThan(0, $refunded->fresh()->returns()->count());
        $this->assertSame(0, $undone->fresh()->creditedByReturns(), 'a deleted return');
        $this->assertSame(1, $undone->returns()->withTrashed()->count());
        $this->assertSame(0, $unpaidAgain->fresh()->amountPaid(), 'a deleted payment');
        $this->assertSame(3_000, $sentBack->fresh()->creditedByReturns());
        $this->assertSame(0, $sentAndUndone->fresh()->creditedByReturns());

        $paid = Payment::where('payable_type', 'purchase')->where('payable_id', $dollars->id)->firstOrFail();
        $this->assertNotSame(0, (int) $paid->rate_difference, 'a dollar payment at another rate');
        $this->assertNotSame((int) $paid->amount, $dollars->fresh()->amountPaid(), 'settled is not what left the till');
    }

    /** The reason it exists: these pages stop asking once per document. */
    public function test_the_lists_do_not_grow_with_the_shop(): void
    {
        $count = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get($url)->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $pages = [
            'sales history' => route('sales.index'),
            'purchase history' => route('purchases.index'),
            'customer debts' => route('reports.receivable'),
            'supplier debts' => route('reports.payable'),
            'printed sales report' => route('reports.sales', ['from' => today()->subMonth()->toDateString(), 'to' => today()->toDateString()]),
            'printed purchases report' => route('reports.purchases', ['from' => today()->subMonth()->toDateString(), 'to' => today()->toDateString()]),
            'customer page' => route('customers.show', $this->customer),
            'receive a payment' => route('customers.receipts.create', $this->customer),
        ];

        $grow = function (int $times) {
            for ($i = 0; $i < $times; $i++) {
                $this->sell(1, paid: $i % 2 ? 2_000 : 0);
                $this->buy(units: 1, paid: $i % 2 ? 500 : 0);
            }
        };

        $grow(5);
        // Once to warm what any first request loads — settings, currencies —
        // so the two counts below differ only by what the shop holds.
        array_map($count, $pages);
        $before = array_map($count, $pages);
        $grow(15);
        $after = array_map($count, $pages);

        // Fifteen more of each: a page still asking once per document would
        // ask at least fifteen more times. Two is the slack for what is cached
        // by the minute — the bell's count, the list of customer names — which
        // a run sometimes catches warm and sometimes not.
        foreach ($pages as $name => $url) {
            $this->assertLessThanOrEqual($before[$name] + 2, $after[$name], "{$name} asks more as the shop grows: {$before[$name]} queries, then {$after[$name]}");
        }
    }
}
