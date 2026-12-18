<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two small faults the pre-sale review found on the payment screen — PROJECT_DOC
 * Section 9, 2026-12-18:
 *
 * - opened with no document behind it, it answered with an error page;
 * - a single payment dated in a closed period was taken, though Section 8
 *   says nothing dated before the closing date can be created. A receipt
 *   over several invoices already refused it; one payment did not.
 */
class PaymentScreenGuardsTest extends TestCase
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
        $this->customer = Customer::create(['name' => 'Rebwar']);
        $this->supplier = Supplier::create(['name' => 'Bazaar Mobile']);
        $this->product = Product::create([
            'name' => 'Charger', 'sku' => 'CH1',
            'category_id' => Category::create(['name' => 'Chargers'])->id,
            'unit' => 'pcs', 'purchase_price' => 10_000, 'sale_price' => 15_000, 'quantity' => 0,
        ]);
    }

    private function buy(int $units = 10, int $price = 10_000, bool $inDollars = false): Purchase
    {
        return app(PurchaseService::class)->create(
            supplier: $this->supplier,
            lines: [['product_id' => $this->product->id, 'quantity' => $units, 'unit_price' => $price]
                + ($inDollars ? ['entered_currency' => 'USD', 'entered_amount' => (int) round($price * 100 / 1_500)] : [])],
            user: $this->admin, purchaseDate: now()->subDays(10), exchangeRate: $inDollars ? 1_500 : null,
        );
    }

    private function sell(): Sale
    {
        return app(SaleService::class)->create(
            customer: $this->customer,
            lines: [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 15_000]],
            user: $this->admin, saleDate: now()->subDays(10),
        );
    }

    /** Closed up to and including yesterday. */
    private function closeYesterday(): void
    {
        Setting::put('books_closed_before', today()->toDateString());
    }

    private function refusedFor(string $words): \Closure
    {
        return function (?string $error) use ($words) {
            $this->assertStringContainsString($words, (string) $error);

            return true;
        };
    }

    // ---- no document behind it -----------------------------------------------

    public function test_the_payment_screen_with_no_document_goes_back_to_the_list(): void
    {
        $this->actingAs($this->admin)->get(route('payments.create'))
            ->assertRedirect(route('payments.index'))
            ->assertSessionHas('error', $this->refusedFor(__('A payment is recorded from its document. Open the sale or purchase and press Record payment.')));
    }

    public function test_an_unknown_kind_of_document_goes_back_to_the_list_too(): void
    {
        $this->actingAs($this->admin)->get(route('payments.create', ['payable_type' => 'expense', 'payable_id' => 1]))
            ->assertRedirect(route('payments.index'))
            ->assertSessionHas('error');
    }

    public function test_a_document_that_is_not_there_is_not_found(): void
    {
        $this->actingAs($this->admin)->get(route('payments.create', ['payable_type' => 'sale', 'payable_id' => 999_999]))
            ->assertNotFound();
    }

    // ---- closed periods ---------------------------------------------------------

    public function test_a_payment_dated_in_a_closed_period_is_refused(): void
    {
        $this->buy();
        $sale = $this->sell();
        $this->closeYesterday();

        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'sale', 'payable_id' => $sale->id, 'amount' => '15000',
            'direction' => 'in', 'payment_method' => 'cash', 'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor(__('Locked: this date is in a closed period.')));

        $this->assertSame(0, Payment::where('payable_type', 'sale')->count());
        $this->assertSame(15_000, (int) $this->customer->fresh()->balance);

        // Today is open, and the same payment goes in.
        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'sale', 'payable_id' => $sale->id, 'amount' => '15000',
            'direction' => 'in', 'payment_method' => 'cash', 'paid_at' => today()->toDateString(),
        ])->assertSessionMissing('error');

        $this->assertSame(0, (int) $this->customer->fresh()->balance);
    }

    public function test_a_dollar_payment_dated_in_a_closed_period_is_refused(): void
    {
        $purchase = $this->buy(inDollars: true);
        $this->assertNotNull($purchase->fresh()->owedIn());
        $this->closeYesterday();

        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'purchase', 'payable_id' => $purchase->id,
            'foreign_amount' => '10', 'exchange_rate' => 1_500,
            'payment_method' => 'cash', 'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor(__('Locked: this date is in a closed period.')));

        $this->assertSame(0, Payment::count());
    }

    public function test_money_back_on_an_overpaid_dollar_purchase_dated_in_a_closed_period_is_refused(): void
    {
        $purchase = $this->buy(inDollars: true);
        DB::transaction(fn () => app(PaymentService::class)->record(
            payable: $purchase, amount: 120_000, direction: Payment::DIRECTION_OUT, user: $this->admin,
            foreignAmount: 8_000, exchangeRate: 1_500,
        ));
        $this->assertLessThan(0, $purchase->fresh()->amountDue(), 'overpaid, so it takes money back');
        $this->closeYesterday();

        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'purchase', 'payable_id' => $purchase->id, 'amount' => '1000',
            'direction' => 'in', 'payment_method' => 'cash', 'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor(__('Locked: this date is in a closed period.')));

        $this->assertSame(0, Payment::where('direction', 'in')->count());
    }

    public function test_money_back_dated_in_a_closed_period_is_refused(): void
    {
        $purchase = $this->buy(1, 50_000);
        $this->closeYesterday();

        $this->actingAs($this->admin)->post(route('payments.store'), [
            'payable_type' => 'purchase', 'payable_id' => $purchase->id, 'amount' => '1000',
            'direction' => 'in', 'payment_method' => 'cash', 'paid_at' => today()->subDay()->toDateString(),
        ])->assertSessionHas('error', $this->refusedFor(__('Locked: this date is in a closed period.')));

        $this->assertSame(0, Payment::count());
    }
}
