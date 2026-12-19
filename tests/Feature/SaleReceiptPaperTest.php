<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Support\AmountInWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A sale's receipt on an 80mm roll — PROJECT_DOC Section 9b, Soran, 2026-12-19:
 * *"لە ڕێکخستن دیاری بکرێت کامیان بەردەوام بیکات و لە فرۆشتنیش بتوانیت تەنها بۆ
 * ئەو فرۆشتنە بیگۆڕیت"* — Settings says which paper it always prints on, and a
 * sale can change it for that sale only; Settings also decides whether a
 * saved sale prints straight away.
 */
class SaleReceiptPaperTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Product $product;

    private Sale $sale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();

        $this->admin = User::where('email', 'admin@example.com')->firstOrFail();
        $this->customer = Customer::create(['name' => 'Rebwar', 'phone' => '07501234567']);
        $this->product = Product::create([
            'name' => 'Charger 20W', 'sku' => 'CH1',
            'category_id' => Category::create(['name' => 'Chargers'])->id,
            'unit' => 'pcs', 'purchase_price' => 10_000, 'sale_price' => 15_000, 'quantity' => 0,
        ]);

        app(PurchaseService::class)->create(
            supplier: Supplier::create(['name' => 'Bazaar Mobile']),
            lines: [['product_id' => $this->product->id, 'quantity' => 20, 'unit_price' => 10_000]],
            user: $this->admin, purchaseDate: now()->subDay(),
        );

        $this->sale = $this->sell($this->customer, paid: 20_000);
    }

    private function sell(Customer $to, int $paid = 0): Sale
    {
        return app(SaleService::class)->create(
            customer: $to,
            lines: [['product_id' => $this->product->id, 'quantity' => 2, 'unit_price' => 15_000]],
            user: $this->admin, saleDate: now(), amountPaid: $paid,
        );
    }

    private function printed(array $query = []): string
    {
        return $this->actingAs($this->admin)
            ->get(route('sales.print', ['sale' => $this->sale, ...$query]))
            ->assertOk()->getContent();
    }

    private function isRoll(string $page): bool
    {
        return str_contains($page, '<div class="roll">');
    }

    private function isA4(string $page): bool
    {
        return str_contains($page, '<div class="print-sheet">');
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return [
            'shop_name' => 'Test Shop', 'primary_color' => '#0d6efd', 'secondary_color' => '#6c757d',
            'font_family' => 'system-ui, sans-serif', 'sidebar_style' => 'expanded', 'default_theme' => 'light',
            'timezone' => 'Asia/Baghdad', 'usd_rate' => 1320, 'low_stock_threshold' => 5, 'sku_prefix' => 'SS',
            'date_format' => 'Y-m-d', 'units' => "pcs\nkg", 'default_unit' => 'pcs', 'backup_frequency' => 'daily',
            'backup_time' => '02:15', 'backup_weekday' => 5, 'backup_keep_daily' => 14, 'backup_keep_monthly' => 12,
            'label_size' => array_key_first(config('labels.sizes')),
        ];
    }

    private function saleForm(array $more = []): array
    {
        return $more + [
            'customer_id' => $this->customer->id,
            'sale_date' => today()->toDateString(),
            'amount_paid' => 15_000,
            'payment_method' => 'cash',
            'lines' => [['product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 15_000]],
        ];
    }

    // ---- the shop's paper ------------------------------------------------------

    public function test_a_shop_that_never_chose_prints_on_a4_as_before(): void
    {
        Setting::where('key', 'sale_receipt_paper')->delete();
        Setting::flushCache();

        $page = $this->printed();

        $this->assertTrue($this->isA4($page));
        $this->assertFalse($this->isRoll($page));
    }

    public function test_the_roll_carries_the_whole_receipt(): void
    {
        Setting::put('sale_receipt_paper', 'roll');
        Setting::put('invoice_footer', 'Thank you — no returns after 7 days');

        $page = $this->printed();

        $this->assertTrue($this->isRoll($page));
        $this->assertStringContainsString('@page { size: 80mm auto', $page);
        $this->assertStringContainsString('<svg', $page, 'the number as bars');
        $this->assertSame(1, preg_match('/data-receipt-number>([^<]+)</', $page, $number));
        $this->assertSame($this->sale->document_no, $number[1]);
        $this->assertStringContainsString('Rebwar', $page);
        $this->assertStringContainsString('07501234567', $page);
        $this->assertSame(1, substr_count($page, 'data-receipt-line'));
        $this->assertStringContainsString('Charger 20W', $page);
        $this->assertSame(1, preg_match('/data-receipt-total>([^<]+)</', $page, $total));
        $this->assertSame(money(30_000), $total[1]);
        $this->assertSame(1, preg_match('/data-receipt-due>([^<]+)</', $page, $due));
        $this->assertSame(money(10_000, false), $due[1]);
        $this->assertStringContainsString(e(AmountInWords::for(30_000)), $page);
        $this->assertStringContainsString('Thank you — no returns after 7 days', $page);
        $this->assertStringNotContainsString('autoprint-back', $page, 'printed by hand, nothing opens by itself');
    }

    public function test_one_sale_prints_on_the_other_paper_without_changing_the_shops(): void
    {
        Setting::put('sale_receipt_paper', 'roll');

        $this->assertTrue($this->isA4($this->printed(['paper' => 'a4'])));
        $this->assertSame('roll', setting('sale_receipt_paper'), 'the shop\'s paper is untouched');
        $this->assertTrue($this->isRoll($this->printed()), 'and the next print is on it again');

        $page = $this->actingAs($this->admin)->get(route('sales.show', $this->sale))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<a href="([^"]+)"[^>]*id="print-sale">/', $page, $own));
        $this->assertSame(route('sales.print', $this->sale), html_entity_decode($own[1]), 'Print is the shop\'s paper');
        $this->assertSame(1, preg_match('/id="print-sale-other"\s+href="([^"]+)"/', $page, $other));
        $this->assertSame(route('sales.print', ['sale' => $this->sale, 'paper' => 'a4']), html_entity_decode($other[1]));
    }

    public function test_a_paper_that_is_not_one_of_the_two_is_the_shops(): void
    {
        Setting::put('sale_receipt_paper', 'roll');

        $this->assertTrue($this->isRoll($this->printed(['paper' => 'letter'])));
    }

    public function test_a_government_customer_keeps_the_a5_invoice_unless_asked(): void
    {
        Setting::put('sale_receipt_paper', 'roll');
        $this->sale = $this->sell(Customer::create(['name' => 'Police', 'type' => Customer::GOVERNMENT]));

        $page = $this->printed();
        $this->assertFalse($this->isRoll($page));
        $this->assertFalse($this->isA4($page));

        $this->assertTrue($this->isRoll($this->printed(['paper' => 'roll'])));
        $this->assertTrue($this->isA4($this->printed(['paper' => 'a4'])));
    }

    // ---- Settings --------------------------------------------------------------

    public function test_settings_save_the_paper_and_printing_on_save(): void
    {
        $this->actingAs($this->admin)
            ->put(route('settings.update'), [...$this->settings(), 'sale_receipt_paper' => 'roll', 'print_after_sale' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertSame('roll', setting('sale_receipt_paper'));
        $this->assertSame('1', setting('print_after_sale'));

        $page = $this->actingAs($this->admin)->get(route('settings.edit'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<select id="sale_receipt_paper"[^>]*>(.*?)<\/select>/s', $page, $select));
        $this->assertStringContainsString('value="roll" selected', $select[1]);
        $this->assertSame(1, preg_match('/<input[^>]*id="print_after_sale"[^>]*>/', $page, $box));
        $this->assertStringContainsString('checked', $box[0]);

        // Unticked posts nothing, and means off.
        $this->actingAs($this->admin)->put(route('settings.update'), [...$this->settings(), 'sale_receipt_paper' => 'roll'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0', setting('print_after_sale'));
        $this->assertSame('roll', setting('sale_receipt_paper'));
    }

    public function test_a_paper_that_is_not_one_of_the_two_is_refused_in_settings(): void
    {
        $this->actingAs($this->admin)->from(route('settings.edit'))
            ->put(route('settings.update'), [...$this->settings(), 'sale_receipt_paper' => 'letter'])
            ->assertSessionHasErrors('sale_receipt_paper');
    }

    // ---- printing on save -----------------------------------------------------------

    public function test_with_printing_on_save_off_a_sale_lands_on_its_page(): void
    {
        $this->actingAs($this->admin)->post(route('sales.store'), $this->saleForm())
            ->assertRedirect(route('sales.show', Sale::latest('id')->first()));
    }

    public function test_with_printing_on_save_on_a_sale_goes_to_its_receipt_and_back(): void
    {
        Setting::put('sale_receipt_paper', 'roll');
        Setting::put('print_after_sale', '1');

        $this->actingAs($this->admin)->get(route('sales.create'))->assertOk()
            ->assertSee('id="receipt_paper"', false);

        $response = $this->actingAs($this->admin)->post(route('sales.store'), $this->saleForm());
        $sale = Sale::latest('id')->first();
        $response->assertRedirect(route('sales.print', ['sale' => $sale, 'autoprint' => 1]));

        $page = $this->actingAs($this->admin)->get(route('sales.print', ['sale' => $sale, 'autoprint' => 1]))
            ->assertOk()->getContent();
        $this->assertTrue($this->isRoll($page));
        $this->assertStringContainsString('window.print()', $page);
        $this->assertSame(1, preg_match('/<script type="application\/json" id="autoprint-back">([^<]+)<\/script>/', $page, $back));
        $this->assertSame(route('sales.show', $sale), json_decode($back[1]), 'back to the sale, worked out on the server');

        // "Sale saved" waits for the page it was meant for.
        $this->actingAs($this->admin)->get(route('sales.show', $sale))->assertOk()->assertSee(__('Sale saved'));
    }

    public function test_one_sale_can_print_on_the_other_paper_as_it_is_saved(): void
    {
        Setting::put('sale_receipt_paper', 'roll');
        Setting::put('print_after_sale', '1');

        $response = $this->actingAs($this->admin)->post(route('sales.store'), $this->saleForm(['receipt_paper' => 'a4']));
        $sale = Sale::latest('id')->first();
        $response->assertRedirect(route('sales.print', ['sale' => $sale, 'paper' => 'a4', 'autoprint' => 1]));

        $this->assertSame('roll', setting('sale_receipt_paper'), 'for that sale only');

        $page = $this->actingAs($this->admin)->get(route('sales.print', ['sale' => $sale, 'paper' => 'a4', 'autoprint' => 1]))->getContent();
        $this->assertTrue($this->isA4($page));
        $this->assertStringContainsString('id="autoprint-back"', $page, 'the A4 prints itself too');
    }

    public function test_a_government_customers_a5_prints_itself_on_save_too(): void
    {
        Setting::put('print_after_sale', '1');
        $police = Customer::create(['name' => 'Police', 'type' => Customer::GOVERNMENT]);

        $response = $this->actingAs($this->admin)->post(route('sales.store'), $this->saleForm(['customer_id' => $police->id]));
        $sale = Sale::latest('id')->first();
        $response->assertRedirect(route('sales.print', ['sale' => $sale, 'autoprint' => 1]));

        $page = $this->actingAs($this->admin)->get(route('sales.print', ['sale' => $sale, 'autoprint' => 1]))->getContent();
        $this->assertFalse($this->isA4($page));
        $this->assertFalse($this->isRoll($page));
        $this->assertStringContainsString('id="autoprint-back"', $page);
    }

    public function test_a_receipt_paper_that_is_not_one_of_the_two_is_refused_on_a_sale(): void
    {
        $this->actingAs($this->admin)->from(route('sales.create'))
            ->post(route('sales.store'), $this->saleForm(['receipt_paper' => 'letter']))
            ->assertSessionHasErrors('receipt_paper');

        $this->assertSame(1, Sale::count());
    }

    public function test_the_new_sale_screen_asks_for_a_paper_only_while_printing_on_save(): void
    {
        $this->actingAs($this->admin)->get(route('sales.create'))->assertOk()
            ->assertDontSee('id="receipt_paper"', false);
    }
}
