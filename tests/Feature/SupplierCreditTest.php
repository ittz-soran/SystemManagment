<?php

namespace Tests\Feature;

use App\Models\AccountTransaction;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DailyTotals;
use App\Services\DataIntegrityService;
use App\Services\LedgerService;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Support\SupplierCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Money the supplier keeps — PROJECT_DOC Section 7, Soran, 2026-12-18:
 * *"سیستەمەکە بڵێت ئایا پارەگەی دەگەڕێتەوە یان لای خۆی هەڵیگرتوە واتە لە حسابی
 * دابینکەر بە سالب دەبێت بۆ کڕینەکان دوای ئەوە"* — the system should ask whether
 * the money comes back or the supplier keeps it, so the supplier's account goes
 * negative, for the purchases after that.
 *
 * On his copy one supplier was paid 297,100 past what was owed, and the ledger
 * floored the payment at zero: the money left the till and the books.
 *
 * Every test starts from a purchase owing 300,000.
 */
class SupplierCreditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Supplier $supplier;

    private Product $product;

    private Purchase $owing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->supplier = Supplier::create(['name' => 'Bazaar Mobile']);
        $this->product = Product::create([
            'name' => 'Charger', 'sku' => 'CH1',
            'category_id' => Category::create(['name' => 'Chargers'])->id,
            'unit' => 'pcs', 'purchase_price' => 10_000, 'sale_price' => 15_000, 'quantity' => 0,
        ]);

        $this->owing = $this->buy(30, 10_000);

        $this->assertSame(300_000, $this->balance());
    }

    private function buy(int $units, int $price, int $paid = 0): Purchase
    {
        return app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => $units, 'unit_price' => $price]],
            user: $this->admin, purchaseDate: now(), amountPaid: $paid,
        );
    }

    private function pay(Purchase|Sale|Supplier $payable, int $amount, array $more = [])
    {
        return $this->actingAs($this->admin)->post(route('payments.store'), $more + [
            'payable_type' => $payable->getMorphClass(),
            'payable_id' => $payable->id,
            'amount' => (string) $amount,
            'direction' => $payable instanceof Purchase ? 'out' : 'in',
            'payment_method' => 'cash',
            'paid_at' => today()->toDateString(),
        ]);
    }

    private function balance(): int
    {
        return (int) $this->supplier->fresh()->balance;
    }

    private function held(): int
    {
        return SupplierCredit::held($this->supplier);
    }

    /** Refused, and for this reason — not for whichever other check got there first. */
    private function refusedFor(string $words): \Closure
    {
        return function (?string $error) use ($words) {
            $this->assertStringContainsString($words, (string) $error);

            return true;
        };
    }

    /** Pays 500,000 on the 300,000 purchase and has the supplier keep the 200,000. */
    private function keep200(): Payment
    {
        $this->pay($this->owing, 500_000, ['the_rest' => 'keep'])->assertSessionMissing('error');

        return Payment::where('payable_type', 'supplier')->sole();
    }

    private function check(string $key): array
    {
        return collect(app(DataIntegrityService::class)->run()['checks'])->firstWhere('key', $key);
    }

    // ---- paying past what a purchase owes ----------------------------------

    public function test_paying_past_what_is_owed_with_no_answer_is_refused(): void
    {
        $this->pay($this->owing, 500_000)
            ->assertSessionHas('error', $this->refusedFor(__(':document owes only :due. Say whether :supplier gives the rest back or keeps it.', [
                'document' => $this->owing->document_no, 'due' => money(300_000), 'supplier' => 'Bazaar Mobile',
            ])));

        $this->assertSame(0, Payment::count());
        $this->assertSame(300_000, $this->balance());
    }

    public function test_the_rest_given_back_records_only_what_was_owed(): void
    {
        $this->pay($this->owing, 500_000, ['the_rest' => 'back'])->assertSessionMissing('error');

        $this->assertSame([300_000], Payment::pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(0, $this->owing->fresh()->amountDue());
        $this->assertSame(0, $this->balance());
        $this->assertSame(0, $this->held());
    }

    public function test_the_rest_kept_goes_on_account_and_takes_the_supplier_below_zero(): void
    {
        $kept = $this->keep200();

        $this->assertSame(0, $this->owing->fresh()->amountDue(), 'what was owed went on the purchase');
        $this->assertSame(300_000, (int) $this->owing->payments()->sole()->amount);

        // The enum words MariaDB would refuse if the migration had missed them.
        $this->assertSame('supplier', $kept->payable_type);
        $this->assertSame(Payment::DIRECTION_OUT, $kept->direction);
        $this->assertSame('cash', $kept->payment_method);
        $this->assertSame(200_000, (int) $kept->amount);

        $this->assertSame(-200_000, $this->balance(), 'below zero: the supplier is holding it');
        $this->assertSame(200_000, $this->held());

        $entry = AccountTransaction::where('reference_type', 'payment')->sole();
        $this->assertSame((int) $kept->id, (int) $entry->reference_id);
        $this->assertSame(-200_000, (int) $entry->amount);
    }

    public function test_it_is_real_money_out_in_the_days_totals(): void
    {
        $this->keep200();

        $cash = app(DailyTotals::class)->cash(today()->startOfDay(), today()->endOfDay());

        $this->assertSame(500_000, array_sum($cash['out']), 'all 500,000 left the till');
    }

    public function test_a_purchase_that_owes_nothing_keeps_it_all_or_records_nothing(): void
    {
        $paid = $this->buy(1, 50_000, paid: 50_000);

        $this->pay($paid, 20_000, ['the_rest' => 'back'])
            ->assertSessionHas('error', $this->refusedFor(__(':document owes nothing, so there is nothing to record.', ['document' => $paid->document_no])));
        $this->assertSame(1, Payment::count());

        $this->pay($paid, 20_000, ['the_rest' => 'keep'])->assertSessionMissing('error');

        $this->assertSame(20_000, (int) Payment::where('payable_type', 'supplier')->sole()->amount);
        $this->assertSame(1, $paid->payments()->count(), 'nothing more on the purchase');
        $this->assertSame(20_000, $this->held());
    }

    public function test_the_payment_screen_asks_the_question(): void
    {
        $page = $this->actingAs($this->admin)
            ->get(route('payments.create', ['payable_type' => 'purchase', 'payable_id' => $this->owing->id]))
            ->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<fieldset[^>]*id="the-rest"[^>]*data-due="300000"/', $page));
        $this->assertStringContainsString('name="the_rest" value="back"', $page);
        $this->assertStringContainsString('name="the_rest" value="keep"', $page);
        $this->assertStringNotContainsString('<option value="credit"', $page, 'nothing held yet, so nothing to pay from');
    }

    // ---- using it, by hand -------------------------------------------------

    public function test_the_next_purchase_is_paid_from_it_by_hand(): void
    {
        $this->keep200();
        $next = $this->buy(25, 10_000);

        $this->assertSame(50_000, $this->balance(), 'the account nets it at once');
        $this->assertSame(250_000, $next->fresh()->amountDue(), 'but the purchase owes until it is used — by hand');

        $page = $this->actingAs($this->admin)
            ->get(route('payments.create', ['payable_type' => 'purchase', 'payable_id' => $next->id]))
            ->assertOk()->getContent();
        $this->assertStringContainsString('<option value="credit"', $page);

        $ledgerRows = AccountTransaction::count();

        $this->pay($next, 200_000, ['payment_method' => 'credit'])->assertSessionMissing('error');

        $used = $next->payments()->sole();
        $this->assertSame(Payment::METHOD_CREDIT, $used->payment_method);
        $this->assertSame(50_000, $next->fresh()->amountDue());
        $this->assertSame(50_000, $this->balance(), 'no money moved, so the balance did not');
        $this->assertSame($ledgerRows, AccountTransaction::count(), 'and nothing was posted');
        $this->assertSame(0, $this->held());

        $cash = app(DailyTotals::class)->cash(today()->startOfDay(), today()->endOfDay());
        $this->assertSame(500_000, array_sum($cash['out']), 'credit is not cash');
    }

    public function test_credit_pays_no_more_than_the_purchase_owes_or_the_supplier_holds(): void
    {
        $this->keep200();
        $small = $this->buy(5, 10_000);
        $big = $this->buy(30, 10_000);

        $this->pay($small, 60_000, ['payment_method' => 'credit'])
            ->assertSessionHas('error', $this->refusedFor(__('From the credit, :document can take at most :most — it owes :due and :supplier is holding :held.', [
                'document' => $small->document_no, 'most' => money(50_000), 'due' => money(50_000),
                'supplier' => 'Bazaar Mobile', 'held' => money(200_000),
            ])));

        $this->pay($big, 200_001, ['payment_method' => 'credit'])
            ->assertSessionHas('error', $this->refusedFor(money(200_000)));

        $this->assertSame(0, Payment::where('payment_method', 'credit')->count());
    }

    public function test_credit_needs_something_held_and_pays_only_purchases(): void
    {
        $this->pay($this->owing, 1_000, ['payment_method' => 'credit'])
            ->assertSessionHas('error', $this->refusedFor(__(':supplier is not holding any money of yours.', ['supplier' => 'Bazaar Mobile'])));

        $customer = Customer::create(['name' => 'Rebwar']);
        $sale = app(SaleService::class)->create(
            customer: $customer, lines: [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 15_000]],
            user: $this->admin, saleDate: now(),
        );

        $this->pay($sale, 1_000, ['payment_method' => 'credit'])
            ->assertSessionHas('error', $this->refusedFor(__('Credit with the supplier only pays a purchase.')));

        $this->assertSame(0, Payment::count());
    }

    public function test_deleting_a_payment_from_credit_gives_the_credit_back(): void
    {
        $this->keep200();
        $next = $this->buy(25, 10_000);
        $this->pay($next, 200_000, ['payment_method' => 'credit']);

        $this->actingAs($this->admin)->delete(route('payments.destroy', $next->payments()->sole()))
            ->assertSessionMissing('error');

        $this->assertSame(200_000, $this->held());
        $this->assertSame(250_000, $next->fresh()->amountDue());
        $this->assertSame(50_000, $this->balance());
    }

    // ---- money back, and undoing ---------------------------------------------

    public function test_money_back_from_the_supplier_comes_off_what_they_hold(): void
    {
        $this->keep200();

        $page = $this->actingAs($this->admin)->get(route('suppliers.show', $this->supplier))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="supplier-balance">\s*([^<]+?)\s*</', $page, $shown));
        $this->assertSame(money(200_000), $shown[1]);
        $this->assertStringContainsString(__('The supplier owes the shop'), $page);
        $this->assertStringContainsString('id="money-back"', $page);
        $this->assertStringContainsString('data-held', $page);

        $this->actingAs($this->admin)
            ->get(route('payments.create', ['payable_type' => 'supplier', 'payable_id' => $this->supplier->id]))
            ->assertOk()->assertSeeText(__('Money back from the supplier'));

        $this->pay($this->supplier, 200_001)
            ->assertSessionHas('error', $this->refusedFor(__(':supplier is holding only :held of yours.', ['supplier' => 'Bazaar Mobile', 'held' => money(200_000)])));

        $this->pay($this->supplier, 150_000)->assertSessionMissing('error');

        $back = Payment::where('payable_type', 'supplier')->where('direction', 'in')->sole();
        $this->assertSame(150_000, (int) $back->amount);
        $this->assertSame(-50_000, $this->balance());
        $this->assertSame(50_000, $this->held());

        $this->actingAs($this->admin)->get(route('payments.show', $back))->assertOk();
        $this->actingAs($this->admin)->get(route('payments.edit', $back))->assertOk();
        $this->actingAs($this->admin)->get(route('payments.index'))->assertOk()->assertSee($back->document_no);
    }

    public function test_money_paid_to_a_supplier_on_account_is_refused_from_the_screen(): void
    {
        $this->pay($this->supplier, 10_000, ['direction' => 'out'])
            ->assertSessionHas('error', $this->refusedFor(__('Money paid to a supplier is paid on a purchase.')));

        $this->assertSame(0, Payment::count());
    }

    public function test_what_was_kept_cannot_be_deleted_once_it_has_paid_for_something(): void
    {
        $kept = $this->keep200();
        $next = $this->buy(25, 10_000);
        $this->pay($next, 150_000, ['payment_method' => 'credit']);

        $this->actingAs($this->admin)->delete(route('payments.destroy', $kept));

        $this->assertNotSoftDeleted($kept);
        $this->assertSame(50_000, $this->held());
        $this->assertSame(50_000, $this->balance(), '250,000 bought less the 200,000 held');

        $this->actingAs($this->admin)->put(route('payments.update', $kept), [
            'amount' => '100000', 'direction' => 'out', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionHas('error');

        $this->assertSame(200_000, (int) $kept->fresh()->amount);
        $this->assertSame(50_000, $this->held(), 'rolled back whole');
    }

    public function test_what_was_kept_can_be_deleted_while_nothing_has_used_it(): void
    {
        $kept = $this->keep200();

        $this->actingAs($this->admin)->delete(route('payments.destroy', $kept))->assertSessionMissing('error');

        $this->assertSoftDeleted($kept);
        $this->assertSame(0, $this->balance());
        $this->assertSame(0, $this->held());
    }

    // ---- returns ask the same --------------------------------------------------

    private function sendBack(Purchase $purchase, int $units, ?string $theRest = null)
    {
        return $this->actingAs($this->admin)->post(route('purchase-returns.store', $purchase), array_filter([
            'return_date' => today()->toDateString(),
            'payment_method' => 'cash',
            'the_rest' => $theRest,
            'lines' => [['purchase_item_id' => $purchase->items()->sole()->id, 'quantity' => $units]],
        ]));
    }

    public function test_a_return_past_what_is_owed_can_be_kept(): void
    {
        $this->pay($this->owing, 300_000)->assertSessionMissing('error');

        $this->sendBack($this->owing, 5, 'keep')->assertSessionMissing('error');

        $entry = AccountTransaction::where('type', AccountTransaction::TYPE_CREDIT)->sole();
        $this->assertSame(-50_000, (int) $entry->amount);
        $this->assertSame('purchase_return', $entry->reference_type);
        $this->assertSame(0, Payment::where('direction', 'in')->count(), 'no cash came back');

        $this->assertSame(0, $this->owing->fresh()->creditedByReturns(), 'kept, not taken off the purchase');
        $this->assertSame(0, $this->owing->fresh()->amountDue());
        $this->assertSame(-50_000, $this->balance());
        $this->assertSame(50_000, $this->held());
    }

    public function test_a_return_past_what_is_owed_still_comes_back_as_cash_by_default(): void
    {
        $this->pay($this->owing, 300_000)->assertSessionMissing('error');

        $this->sendBack($this->owing, 5)->assertSessionMissing('error');

        $this->assertSame(50_000, (int) Payment::where('direction', 'in')->sole()->amount);
        $this->assertSame(0, AccountTransaction::where('type', AccountTransaction::TYPE_CREDIT)->count());
        $this->assertSame(0, $this->balance());
        $this->assertSame(0, $this->held());
    }

    public function test_a_return_comes_off_the_purchase_even_while_the_supplier_holds_credit(): void
    {
        $paid = $this->buy(1, 50_000, paid: 50_000);
        $this->pay($paid, 100_000, ['the_rest' => 'keep']);
        $this->assertSame(200_000, $this->balance(), '300,000 owed less 100,000 held');

        // 250,000 back on a purchase owing 300,000: all of it comes off that
        // purchase. Measured against the balance it would have handed 50,000
        // back as cash while the purchase still owed.
        $this->sendBack($this->owing, 25, 'back')->assertSessionMissing('error');

        $this->assertSame(0, Payment::where('direction', 'in')->count());
        $this->assertSame(50_000, $this->owing->fresh()->amountDue());
        $this->assertSame(100_000, $this->held(), 'what was held is untouched');
        $this->assertSame(-50_000, $this->balance());
    }

    public function test_the_return_screen_asks_too(): void
    {
        $page = $this->actingAs($this->admin)->get(route('purchase-returns.create', $this->owing))->assertOk()->getContent();

        $this->assertStringContainsString('id="the-rest"', $page);
        $this->assertStringContainsString('name="the_rest" value="keep"', $page);
        $this->assertStringContainsString('const owed = 300000;', $page);
    }

    public function test_a_return_whose_kept_credit_was_used_cannot_be_deleted(): void
    {
        $this->pay($this->owing, 300_000);
        $this->sendBack($this->owing, 5, 'keep');
        $return = $this->owing->returns()->sole();

        $next = $this->buy(5, 10_000);
        $this->pay($next, 30_000, ['payment_method' => 'credit'])->assertSessionMissing('error');

        $this->actingAs($this->admin)->delete(route('purchase-returns.destroy', $return))
            ->assertSessionHas('error', $this->refusedFor(__(':supplier is holding only :held of yours, and the rest has already been used on purchases. Remove that first.', [
                'supplier' => 'Bazaar Mobile', 'held' => money(20_000),
            ])));

        $this->assertNotSoftDeleted($return);
        $this->assertSame(20_000, $this->held());

        $this->actingAs($this->admin)->delete(route('payments.destroy', $next->payments()->sole()));
        $this->actingAs($this->admin)->delete(route('purchase-returns.destroy', $return))->assertSessionMissing('error');

        $this->assertSoftDeleted($return);
        $this->assertSame(0, $this->held());
        $this->assertSame(50_000, $this->balance(), 'the next purchase, owed in full');
    }

    // ---- customers hold nothing -----------------------------------------------

    public function test_a_customer_cannot_pay_past_what_the_invoice_or_the_account_owes(): void
    {
        $customer = Customer::create(['name' => 'Rebwar']);
        $sell = fn (int $total, int $paid = 0) => app(SaleService::class)->create(
            customer: $customer, lines: [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $total]],
            user: $this->admin, saleDate: now(), amountPaid: $paid,
        );

        $this->buy(5, 10_000, paid: 50_000);
        $owing = $sell(40_000);
        $paidUp = $sell(30_000, paid: 30_000);

        $this->pay($owing, 40_001)
            ->assertSessionHas('error', $this->refusedFor(__(':document owes only :due. Hand the rest back as change.', [
                'document' => $owing->document_no, 'due' => money(40_000),
            ])));

        // 30,000 back on the paid-up invoice comes off the account: the
        // customer now owes 10,000 in all, though the other invoice says 40,000.
        DB::transaction(fn () => app(SaleReturnService::class)->create(
            sale: $paidUp, lines: [['sale_item_id' => $paidUp->items()->sole()->id, 'quantity' => 1]],
            user: $this->admin, returnDate: now(),
        ));
        $this->assertSame(10_000, (int) $customer->fresh()->balance);

        $this->pay($owing, 40_000)
            ->assertSessionHas('error', $this->refusedFor(__(':customer owes only :balance in all — a return on another invoice has already taken off the rest.', [
                'customer' => 'Rebwar', 'balance' => money(10_000),
            ])));

        $this->actingAs($this->admin)->post(route('customers.receipts.store', $customer), [
            'amount' => '40000', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor(money(10_000)));

        $this->assertSame(1, Payment::where('payable_type', 'sale')->count(), 'only the paid-up invoice\'s own');

        $this->pay($owing, 10_000)->assertSessionMissing('error');
        $this->assertSame(0, (int) $customer->fresh()->balance);
    }

    // ---- corrections -------------------------------------------------------------

    public function test_an_edit_cannot_raise_a_payment_past_what_is_owed(): void
    {
        $this->pay($this->owing, 100_000)->assertSessionMissing('error');
        $payment = $this->owing->payments()->sole();

        $edit = fn (array $form) => $this->actingAs($this->admin)->put(route('payments.update', $payment), $form + [
            'amount' => '100000', 'direction' => 'out', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $edit(['amount' => '300001'])->assertSessionHas('error', $this->refusedFor(__(':document owes less than that. Record anything past what it owes as a new payment, which asks what becomes of it.', [
            'document' => $this->owing->document_no,
        ])));
        $this->assertSame(100_000, (int) $payment->fresh()->amount);
        $this->assertSame(200_000, $this->balance(), 'rolled back whole');

        $edit(['amount' => '300000'])->assertSessionMissing('error');
        $this->assertSame(0, $this->balance());

        $edit(['amount' => '300000', 'payment_method' => 'credit'])
            ->assertSessionHas('error', $this->refusedFor(__('A payment from credit stays one, and a payment in money cannot become one. Delete it and record it again.')));
    }

    public function test_a_date_put_right_on_an_old_overpayment_is_not_refused(): void
    {
        // Paid the old way: past what was owed, with the ledger floored.
        $payment = DB::transaction(function () {
            $payment = app(PaymentService::class)->record(
                payable: $this->owing, amount: 350_000, direction: Payment::DIRECTION_OUT, user: $this->admin,
            );
            app(LedgerService::class)->post(
                account: $this->supplier->fresh(), type: AccountTransaction::TYPE_PAYMENT,
                amount: -300_000, reference: $this->owing, user: $this->admin,
            );

            return $payment;
        });

        $this->actingAs($this->admin)->put(route('payments.update', $payment), [
            'amount' => '350000', 'direction' => 'out', 'payment_method' => 'bank',
            'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionMissing('error');

        $this->assertSame('bank', $payment->fresh()->payment_method);
    }

    // ---- the health check ----------------------------------------------------------

    public function test_money_that_went_missing_is_named_and_money_back_clears_it(): void
    {
        $this->assertSame(0, $this->check('account_documents')['failed']);

        // His PUR-00059, the old way: 297,100 past what was owed, floored.
        DB::transaction(function () {
            app(PaymentService::class)->record(
                payable: $this->owing, amount: 597_100, direction: Payment::DIRECTION_OUT, user: $this->admin,
            );
            app(LedgerService::class)->post(
                account: $this->supplier->fresh(), type: AccountTransaction::TYPE_PAYMENT,
                amount: -300_000, reference: $this->owing, user: $this->admin,
            );
        });

        $check = $this->check('account_documents');
        $this->assertSame(1, $check['failed']);
        $this->assertSame('Bazaar Mobile', $check['examples'][0]['what']);
        $this->assertStringContainsString(money(297_100), $check['examples'][0]['says']);
        $this->assertSame(-297_100, $this->held());

        // What he will do: record the money he got back, on the purchase.
        $this->pay($this->owing, 297_100, ['direction' => 'in'])->assertSessionMissing('error');

        $this->assertSame(0, $this->owing->fresh()->amountDue());
        $this->assertSame(0, $this->balance());
        $this->assertSame(0, $this->held());
        $this->assertSame(0, $this->check('account_documents')['failed']);
    }

    /**
     * His PUR-00059 exactly: owed in dollars, overpaid by a return, the
     * overpayment dropped by the floor elsewhere — and the money handed back.
     */
    public function test_an_overpaid_dollar_purchase_takes_the_money_back(): void
    {
        $usd = \App\Models\Currency::where('code', 'USD')->firstOrFail();
        $this->pay($this->owing, 300_000)->assertSessionMissing('error');
        $dollars = app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 17_000,
                'entered_currency' => 'USD', 'entered_amount' => 1_000]],
            user: $this->admin, purchaseDate: now(), exchangeRate: 1_700,
        );
        $this->assertSame($usd->code, $dollars->fresh()->owedIn()?->code);
        $this->assertSame(170_000, $dollars->fresh()->amountDue());

        // Overpaid by 34,000 ($20) the old way, with nothing else owed, so
        // the ledger floored it and the 34,000 left the books.
        DB::transaction(function () use ($dollars) {
            app(PaymentService::class)->record(
                payable: $dollars, amount: 204_000, direction: Payment::DIRECTION_OUT, user: $this->admin,
                foreignAmount: 12_000, exchangeRate: 1_700,
            );
            app(LedgerService::class)->post(
                account: $this->supplier->fresh(), type: AccountTransaction::TYPE_PAYMENT,
                amount: -min(204_000, $this->balance()), reference: $dollars, user: $this->admin,
            );
        });
        $this->assertSame(-34_000, $dollars->fresh()->amountDue());
        $this->assertSame(-2_000, $dollars->fresh()->foreignDue());
        $this->assertSame(-34_000, $this->held(), 'missing');

        $page = $this->actingAs($this->admin)
            ->get(route('payments.create', ['payable_type' => 'purchase', 'payable_id' => $dollars->id]))
            ->assertOk()->getContent();
        $this->assertStringContainsString('id="money-back-form"', $page);

        $this->pay($dollars, 34_001, ['direction' => 'in'])
            ->assertSessionHas('error', $this->refusedFor(__(':document is overpaid by only :over.', ['document' => $dollars->document_no, 'over' => money(34_000)])));

        $this->pay($dollars, 34_000, ['direction' => 'in'])->assertSessionMissing('error');

        $back = $dollars->payments()->where('direction', 'in')->sole();

        $page = $this->actingAs($this->admin)->get(route('purchases.show', $dollars))->assertOk()->getContent();
        preg_match_all('/data-payment-amount>([^<]+)</', $page, $amounts);
        $this->assertEqualsCanonicalizing(['204,000', '−34,000'], $amounts[1], 'money back reads as money back');
        $this->assertSame(2_000, (int) $back->foreign_amount, '$20 at the purchase\'s own rate');
        $this->assertSame(0, $dollars->fresh()->amountDue());
        $this->assertSame(0, $dollars->fresh()->foreignDue());
        $this->assertSame(0, $this->balance(), 'the ledger never had it, so it did not move');
        $this->assertSame(0, $this->held());
        $this->assertSame(0, $this->check('account_documents')['failed']);

        // Corrected, it keeps its dollars in step — and stays within what was over.
        $edit = fn (string $amount) => $this->actingAs($this->admin)->put(route('payments.update', $back), [
            'amount' => $amount, 'direction' => 'in', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ]);

        $edit('17000')->assertSessionMissing('error');
        $this->assertSame(1_000, (int) $back->fresh()->foreign_amount);
        $this->assertSame(-1_000, $dollars->fresh()->foreignDue());

        $edit('34001')->assertSessionHas('error', $this->refusedFor(__(':document is overpaid by only :over.', [
            'document' => $dollars->document_no, 'over' => money(34_000),
        ])));
        $this->assertSame(17_000, (int) $back->fresh()->amount);
    }

    public function test_a_dollar_purchase_that_is_not_overpaid_takes_no_money_back(): void
    {
        $dollars = app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 17_000,
                'entered_currency' => 'USD', 'entered_amount' => 1_000]],
            user: $this->admin, purchaseDate: now(), exchangeRate: 1_700,
        );

        $this->pay($dollars, 1_000, ['direction' => 'in'])
            ->assertSessionHas('error', $this->refusedFor(__('Money back from the supplier goes through a purchase return — :document is not overpaid.', ['document' => $dollars->document_no])));

        $this->assertSame(0, Payment::count());
    }

    public function test_credit_held_on_purpose_is_not_a_finding(): void
    {
        $this->keep200();

        $this->assertSame(0, $this->check('account_documents')['failed']);
        $this->assertSame(0, $this->check('orphan_links')['failed'], 'a payment on account points at its supplier');
        $this->assertSame(0, $this->check('overpaid')['failed'], 'the purchase was paid exactly');
    }

    public function test_a_payment_on_account_whose_supplier_is_gone_is_named(): void
    {
        $gone = Supplier::create(['name' => 'Gone']);
        $payment = DB::transaction(fn () => app(PaymentService::class)->recordOnAccount(
            $gone, 5_000, Payment::DIRECTION_OUT, $this->admin, 'cash', now(),
        ));

        DB::table('account_transactions')->where('accountable_type', 'supplier')->where('accountable_id', $gone->id)->delete();
        DB::table('suppliers')->where('id', $gone->id)->delete();

        $check = $this->check('orphan_links');
        $this->assertSame(1, $check['failed']);
        $this->assertSame(__('a payment').' · #'.$payment->id, $check['examples'][0]['what']);
    }

    public function test_a_customer_account_that_disagrees_with_its_invoices_is_named(): void
    {
        $customer = Customer::create(['name' => 'Rebwar']);
        app(SaleService::class)->create(
            customer: $customer, lines: [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 15_000]],
            user: $this->admin, saleDate: now(),
        );
        $this->buy(1, 10_000, paid: 10_000);

        $this->assertSame(0, $this->check('account_documents')['failed']);

        $customer->forceFill(['balance' => 5_000])->save();
        AccountTransaction::where('accountable_type', 'customer')->update(['balance_after' => 5_000, 'amount' => 5_000]);

        $check = $this->check('account_documents');
        $this->assertSame(1, $check['failed']);
        $this->assertSame('Rebwar', $check['examples'][0]['what']);
    }
}
