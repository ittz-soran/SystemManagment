<?php

namespace Tests\Feature;

use App\Models\AccountTransaction;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\SaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One payment over several invoices — PROJECT_DOC Section 9, Soran, 2026-12-02:
 * *"when customer want pay 25000 to decrease on his acc i cant directly -25,000
 * to acc because this 34,000 not all on one invoice, and i want have this
 * invoices are have remaining balance as another table like Statement"*.
 *
 * His customer, Aso Kara, owes 34,000 on three invoices: 5,000, 19,000 and
 * 10,000. Every test starts from that.
 */
class ReceiptTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $aso;

    private Supplier $supplier;

    private Product $product;

    /** @var list<Sale> oldest first: owes 5,000, 19,000, 10,000 */
    private array $owing;

    private Sale $paidUp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->aso = Customer::create(['name' => 'Aso Kara']);
        $this->supplier = Supplier::create(['name' => 'Bazaar Mobile']);
        $this->product = Product::create([
            'name' => 'Cable', 'sku' => 'CB1',
            'category_id' => Category::create(['name' => 'Cables'])->id,
            'unit' => 'pcs', 'purchase_price' => 1_000, 'sale_price' => 5_000, 'quantity' => 0,
        ]);

        $this->buy(units: 50, price: 1_000, paid: 50_000, daysAgo: 90);

        // Out of date order on purpose: the table and the split go by date.
        $this->paidUp = $this->sell(28_000, paid: 28_000, daysAgo: 70);
        $middle = $this->sell(19_000, daysAgo: 7);
        $oldest = $this->sell(5_000, daysAgo: 36);
        $newest = $this->sell(10_000, daysAgo: 2);

        $this->owing = [$oldest, $middle, $newest];

        $this->assertSame(34_000, (int) $this->aso->refresh()->balance);
    }

    private function sell(int $total, int $paid = 0, int $daysAgo = 0, ?Customer $to = null): Sale
    {
        return app(SaleService::class)->create(
            customer: $to ?? $this->aso,
            lines: [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $total]],
            user: $this->admin, saleDate: now()->subDays($daysAgo), amountPaid: $paid,
        );
    }

    private function buy(int $units, int $price, int $paid = 0, int $daysAgo = 0): Purchase
    {
        return app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => $units, 'unit_price' => $price]],
            user: $this->admin, purchaseDate: now()->subDays($daysAgo), amountPaid: $paid,
        );
    }

    private function receive(array $form, ?Customer $from = null)
    {
        return $this->actingAs($this->admin)->post(route('customers.receipts.store', $from ?? $this->aso), $form + [
            'payment_method' => 'cash',
            'paid_at' => today()->toDateString(),
        ]);
    }

    /** Refused, and for this reason — not for whichever other check got there first. */
    private function refusedFor(string $words): \Closure
    {
        return function (?string $error) use ($words) {
            $this->assertStringContainsString($words, (string) $error);

            return true;
        };
    }

    /** @return list<int> what each of the three still owes, oldest first */
    private function dues(): array
    {
        return array_map(fn (Sale $sale) => $sale->fresh()->amountDue(), $this->owing);
    }

    public function test_the_customer_page_lists_what_each_invoice_still_owes_oldest_first(): void
    {
        $page = $this->actingAs($this->admin)->get(route('customers.show', $this->aso))->assertOk()->getContent();

        preg_match_all('/data-still-owed="([^"]+)"/', $page, $rows);
        $this->assertSame(array_map(fn (Sale $sale) => $sale->document_no, $this->owing), $rows[1],
            'oldest first, and the paid-up invoice left out');

        $this->assertSame(1, preg_match('/<tfoot>.*?<td class="money">([^<]+)<\/td>/s', substr($page, strpos($page, 'id="still-owed"')), $total));
        $this->assertSame('34,000', trim($total[1]));
        $this->assertStringContainsString(route('customers.receipts.create', $this->aso), $page);
        $this->assertStringNotContainsString('data-not-on-a-document', $page);
    }

    public function test_a_payment_goes_on_the_oldest_first(): void
    {
        $this->receive(['amount' => '25000'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertSame([0, 0, 9_000], $this->dues());
        $this->assertSame(9_000, (int) $this->aso->refresh()->balance);

        $payments = Payment::whereNotNull('receipt_no')->orderBy('id')->get();
        $this->assertSame([5_000, 19_000, 1_000], $payments->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame([$this->owing[0]->id, $this->owing[1]->id, $this->owing[2]->id], $payments->pluck('payable_id')->map(fn ($id) => (int) $id)->all());
        $this->assertCount(1, $payments->pluck('receipt_no')->unique());
        $this->assertMatchesRegularExpression('/^RCP-\d{5}$/', $payments->first()->receipt_no);
        $this->assertSame(['in'], $payments->pluck('direction')->unique()->values()->all());

        // Posted as three ordinary payments, each against its own invoice, the
        // receipt number as the note — the statement says which receipt.
        $posted = AccountTransaction::where('accountable_type', 'customer')->where('accountable_id', $this->aso->id)
            ->where('notes', $payments->first()->receipt_no)->orderBy('id')->get();
        $this->assertSame([-5_000, -19_000, -1_000], $posted->pluck('amount')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(['payment'], $posted->pluck('type')->unique()->values()->all());
    }

    public function test_the_lines_can_be_changed_before_saving(): void
    {
        [$oldest, $middle, $newest] = $this->owing;

        $this->receive(['amount' => '25000', 'shares' => [
            $oldest->id => '', $middle->id => '15000', $newest->id => '10000',
        ]])->assertSessionMissing('error');

        $this->assertSame([5_000, 4_000, 0], $this->dues());
        $this->assertSame(9_000, (int) $this->aso->refresh()->balance);
        $this->assertSame(2, Payment::whereNotNull('receipt_no')->count(), 'nothing for a line left empty');
    }

    public function test_more_than_is_owed_is_refused(): void
    {
        $this->receive(['amount' => '40000'])->assertSessionHas('error', $this->refusedFor('more than is owed'));

        $this->assertSame(0, Payment::whereNotNull('receipt_no')->count());
        $this->assertSame(34_000, (int) $this->aso->refresh()->balance);
    }

    public function test_lines_that_do_not_add_up_are_refused(): void
    {
        [$oldest, $middle] = $this->owing;

        $this->receive(['amount' => '25000', 'shares' => [$oldest->id => '5000', $middle->id => '19000']])
            ->assertSessionHas('error', $this->refusedFor('add up to'));

        $this->assertSame([5_000, 19_000, 10_000], $this->dues());
        $this->assertSame(0, Payment::whereNotNull('receipt_no')->count());
    }

    public function test_a_line_above_what_its_invoice_owes_is_refused(): void
    {
        [$oldest, $middle] = $this->owing;

        $this->receive(['amount' => '25000', 'shares' => [$oldest->id => '6000', $middle->id => '19000']])
            ->assertSessionHas('error', $this->refusedFor($oldest->document_no.' owes only'));

        $this->assertSame([5_000, 19_000, 10_000], $this->dues());
    }

    /**
     * ⚠️ What an invoice owes is read again after it is locked. A form opened
     * before somebody else took the money shows the old figure; saving it must
     * be refused rather than paying the invoice twice.
     */
    public function test_an_invoice_already_paid_since_the_form_opened_is_refused(): void
    {
        [$oldest] = $this->owing;

        $this->receive(['amount' => '5000'])->assertSessionMissing('error');
        $this->assertSame(0, $oldest->fresh()->amountDue());

        // The same form again, with the line still on the oldest.
        $this->receive(['amount' => '5000', 'shares' => [$oldest->id => '5000']])
            ->assertSessionHas('error', $this->refusedFor($oldest->document_no.' owes only'));

        $this->assertSame(0, $oldest->fresh()->amountDue());
        $this->assertSame(29_000, (int) $this->aso->refresh()->balance);
    }

    public function test_an_invoice_of_another_customer_is_refused(): void
    {
        $other = Customer::create(['name' => 'Hawre']);
        $theirs = $this->sell(7_000, to: $other);

        $this->receive(['amount' => '7000', 'shares' => [$theirs->id => '7000']])
            ->assertSessionHas('error', $this->refusedFor('not one of this customer'));

        $this->assertSame(7_000, $theirs->fresh()->amountDue());
        $this->assertSame(34_000, (int) $this->aso->refresh()->balance);
    }

    public function test_a_date_in_a_closed_period_is_refused(): void
    {
        Setting::put('books_closed_before', today()->toDateString());

        $this->actingAs($this->admin)->post(route('customers.receipts.store', $this->aso), [
            'amount' => '25000', 'payment_method' => 'cash', 'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor('closed period'));

        $this->assertSame(0, Payment::whereNotNull('receipt_no')->count());
    }

    public function test_one_receipt_on_screen_and_on_paper(): void
    {
        $this->receive(['amount' => '25000']);
        $number = Payment::whereNotNull('receipt_no')->value('receipt_no');

        $page = $this->actingAs($this->admin)->get(route('receipts.show', $number))->assertOk()->getContent();
        preg_match_all('/data-receipt-payment="([^"]+)"/', $page, $rows);
        $this->assertCount(3, $rows[1]);
        $this->assertSame(1, preg_match('/id="receipt-total">([^<]+)</', $page, $total));
        $this->assertSame('25,000', trim($total[1]));
        $this->assertSame(1, preg_match('/id="receipt-balance">([^<]+)</', $page, $balance));
        $this->assertStringContainsString('9,000', $balance[1]);

        $paper = $this->actingAs($this->admin)->get(route('receipts.print', $number))->assertOk()->getContent();
        $this->assertStringContainsString($number, $paper);
        foreach ($this->owing as $sale) {
            $this->assertStringContainsString($sale->document_no, $paper);
        }
        $this->assertStringContainsString('Aso Kara', $paper);

        // Each payment's own page and the payments list lead back to it.
        $this->actingAs($this->admin)->get(route('payments.show', Payment::where('receipt_no', $number)->first()))
            ->assertOk()->assertSee(route('receipts.show', $number), false);
        $this->actingAs($this->admin)->get(route('payments.index'))
            ->assertOk()->assertSee(route('receipts.show', $number), false);
    }

    public function test_deleting_a_receipt_puts_every_debt_back(): void
    {
        $this->receive(['amount' => '25000']);
        $number = Payment::whereNotNull('receipt_no')->value('receipt_no');

        $this->actingAs($this->admin)->delete(route('receipts.destroy', $number))->assertSessionMissing('error');

        $this->assertSame([5_000, 19_000, 10_000], $this->dues());
        $this->assertSame(34_000, (int) $this->aso->refresh()->balance);
        $this->assertSame(0, Payment::where('receipt_no', $number)->count());
        $this->assertSame(3, Payment::onlyTrashed()->where('receipt_no', $number)->count(), 'hidden, never erased');
        $this->actingAs($this->admin)->get(route('receipts.show', $number))->assertNotFound();
    }

    public function test_a_receipt_follows_a_payment_corrected_on_its_own_page(): void
    {
        $this->receive(['amount' => '25000']);
        $number = Payment::whereNotNull('receipt_no')->value('receipt_no');
        $last = Payment::where('receipt_no', $number)->orderByDesc('id')->first();

        $this->actingAs($this->admin)->delete(route('payments.destroy', $last))->assertSessionMissing('error');

        $page = $this->actingAs($this->admin)->get(route('receipts.show', $number))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/id="receipt-total">([^<]+)</', $page, $total));
        $this->assertSame('24,000', trim($total[1]));
        $this->assertSame(10_000, (int) $this->aso->refresh()->balance);
    }

    public function test_a_supplier_is_paid_the_same_way(): void
    {
        $first = $this->buy(units: 3, price: 1_000, daysAgo: 20);
        $second = $this->buy(units: 5, price: 1_000, daysAgo: 5);
        $this->assertSame(8_000, (int) $this->supplier->refresh()->balance);

        $page = $this->actingAs($this->admin)->get(route('suppliers.show', $this->supplier))->assertOk()->getContent();
        preg_match_all('/data-still-owed="([^"]+)"/', $page, $rows);
        $this->assertSame([$first->document_no, $second->document_no], $rows[1]);

        $this->actingAs($this->admin)->post(route('suppliers.receipts.store', $this->supplier), [
            'amount' => '4000', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionMissing('error');

        $this->assertSame([0, 4_000], [$first->fresh()->amountDue(), $second->fresh()->amountDue()]);
        $this->assertSame(4_000, (int) $this->supplier->refresh()->balance);
        $this->assertSame(['out'], Payment::whereNotNull('receipt_no')->pluck('direction')->unique()->values()->all());
    }

    /** Section 6: owed in dollars, paid in dollars, on its own page. */
    public function test_a_dollar_purchase_is_shown_but_never_split(): void
    {
        $dollars = app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => 4, 'unit_price' => 5_840,
                'entered_amount' => 400, 'entered_currency' => 'USD']],
            user: $this->admin, purchaseDate: now()->subDays(3), amountPaid: 0, exchangeRate: 1_460,
        );
        $this->assertNotNull($dollars->fresh()->owedIn());
        $dinars = $this->buy(units: 2, price: 1_000, daysAgo: 1);

        $form = $this->actingAs($this->admin)->get(route('suppliers.receipts.create', $this->supplier))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="shares['.$dollars->id.']"', $form);
        $this->assertStringContainsString('name="shares['.$dinars->id.']"', $form);

        // Oldest first passes over it to the dinar purchase.
        $this->actingAs($this->admin)->post(route('suppliers.receipts.store', $this->supplier), [
            'amount' => '1000', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionMissing('error');
        $this->assertSame(1_000, $dinars->fresh()->amountDue());
        $this->assertSame(23_360, $dollars->fresh()->amountDue());

        // And a line put on it by hand is refused — with 1,000 still owed in
        // dinars, so nothing but the dollars can be the reason.
        $this->actingAs($this->admin)->post(route('suppliers.receipts.store', $this->supplier), [
            'amount' => '1000', 'shares' => [$dollars->id => '1000'],
            'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor($dollars->document_no.' is owed in USD'));
        $this->assertSame(23_360, $dollars->fresh()->amountDue());
    }

    /**
     * ⚠️ A reader who works in dollars. 5,000 is $3.79 at 1,320, and $3.79 back
     * is 5,003: "all of it" must settle the invoice exactly, not leave it
     * owing −3, and three dollar lines must be checked against the dollar
     * amount as typed.
     */
    public function test_a_reader_in_dollars_settles_an_invoice_exactly(): void
    {
        $this->admin->forceFill(['display_currency' => 'USD'])->save();
        [$oldest, $middle] = $this->owing;

        // $14.39 would be all of the 19,000 too; $10 is part of it.
        $this->receive(['amount' => '13.79', 'shares' => [$oldest->id => '3.79', $middle->id => '10.00']])
            ->assertSessionMissing('error');

        $this->assertSame(0, $oldest->fresh()->amountDue(), 'all of it, typed in dollars, settles it exactly');
        $this->assertSame(5_000, (int) Payment::where('payable_id', $oldest->id)->whereNotNull('receipt_no')->value('amount'));
        $this->assertSame(19_000 - 13_200, $middle->fresh()->amountDue(), 'part of it, converted');
    }

    public function test_nobody_without_the_permission_records_one(): void
    {
        $clerk = User::factory()->create(['role' => 'user']);
        $clerk->permissions()->sync(Permission::whereIn('key', ['customers.view'])->pluck('id'));

        $page = $this->actingAs($clerk)->get(route('customers.show', $this->aso))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="receive-payment"', $page);
        $this->assertStringContainsString('id="still-owed"', $page, 'the table is for anybody who can see the customer');

        $this->actingAs($clerk)->get(route('customers.receipts.create', $this->aso))->assertForbidden();
        $this->actingAs($clerk)->post(route('customers.receipts.store', $this->aso), [
            'amount' => '25000', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertForbidden();
        $this->assertSame(34_000, (int) $this->aso->refresh()->balance);
    }

    public function test_the_receipt_number_is_its_own_sequence(): void
    {
        $this->receive(['amount' => '5000']);
        $this->receive(['amount' => '1000']);

        $numbers = Payment::whereNotNull('receipt_no')->orderBy('id')->pluck('receipt_no')->unique()->values()->all();
        $this->assertCount(2, $numbers);
        $this->assertSame((int) substr($numbers[0], 4) + 1, (int) substr($numbers[1], 4));
    }
}
