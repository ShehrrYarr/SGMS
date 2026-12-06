<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Deal;
use App\Models\PaymentAccount;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Till;
use App\Models\User;
use App\Models\Vendor;
use App\Services\InventoryService;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesShop;
use Tests\Concerns\UsesTill;
use Tests\TestCase;

/**
 * Offline POS: every device is a till with its own number series; it sells
 * from a downloaded copy and sends what it sold (sales, returns, new
 * customers) when the internet is back. Offline sales are always saved and
 * anything unusual is flagged for a manager.
 */
class OfflinePosTest extends TestCase
{
    use CreatesShop, RefreshDatabase, UsesTill;

    protected ProductVariant $shirt;

    protected ProductVariant $chino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShop('Offline Garments');

        $shirt = $this->makeProduct('Oxford Shirt', 2000);
        $chino = $this->makeProduct('Chino', 3000);
        app(PurchaseService::class)->create([
            'branch_id' => $this->main->id,
            'vendor_id' => Vendor::create(['name' => 'Mills'])->id,
            'total_lot_cost' => 3 * 1000 + 5 * 1500,
            'items' => [
                ['product_id' => $shirt->id, 'color_id' => $this->colorId(), 'size_id' => $this->sizeId('M'), 'quantity' => 3, 'cost_per_item' => 1000, 'retail_price' => 2000],
                ['product_id' => $chino->id, 'color_id' => $this->colorId(), 'size_id' => $this->sizeId('L'), 'quantity' => 5, 'cost_per_item' => 1500, 'retail_price' => 3000],
            ],
        ]);

        $variants = ProductVariant::query()->with('product')->get()->keyBy(fn ($v) => $v->product->name);
        $this->shirt = $variants['Oxford Shirt'];
        $this->chino = $variants['Chino'];
    }

    protected function line(ProductVariant $variant, int $qty, float $price, float $discount = 0, array $deal = []): array
    {
        return ['variant_id' => $variant->id, 'quantity' => $qty, 'unit_price' => $price, 'discount' => $discount] + $deal;
    }

    protected function stock(ProductVariant $variant): int
    {
        return app(InventoryService::class)->available($this->main->id, $variant->id);
    }

    public function test_a_device_registers_once_as_the_next_till_of_its_branch(): void
    {
        $device = ['branch_id' => $this->main->id, 'device_id' => 'device-aaaaaaaaaaaaaaaa'];

        $first = $this->postJson(route('app.pos.till'), $device)->assertOk()->json('till');
        $this->assertSame(1, $first['number']);
        $this->assertSame('MAIN-T1', $first['prefix']);
        $this->assertSame($first['id'], $this->postJson(route('app.pos.till'), $device)->json('till.id'));

        $second = $this->postJson(route('app.pos.till'), ['device_id' => 'device-bbbbbbbbbbbbbbbb'] + $device)->json('till');
        $this->assertSame(2, $second['number']);

        // A retired device that comes back is a new till; numbers are never reused.
        Till::query()->find($first['id'])->update(['retired_at' => now()]);
        $this->assertSame(3, $this->postJson(route('app.pos.till'), $device)->json('till.number'));

        // A cashier can't register a till at another branch.
        $other = app(\App\Services\TenantProvisioner::class)->createBranch(['name' => 'Mall', 'code' => 'MALL']);
        $cashier = User::create(['name' => 'Till', 'email' => 'till@offline.test', 'password' => 'password', 'role' => 'cashier', 'branch_id' => $this->main->id]);
        $this->actingAs($cashier, 'web');
        $this->postJson(route('app.pos.till'), ['branch_id' => $other->id, 'device_id' => 'device-cccccccccccccccc'])->assertForbidden();
    }

    public function test_the_till_downloads_what_it_needs_to_sell_offline(): void
    {
        $customer = Customer::create(['name' => 'Ayesha', 'phone' => '03001112233']);
        $this->posCheckout(['items' => [$this->line($this->shirt, 1, 2000)], 'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 2000]]]);
        $till = $this->till();

        $data = $this->getJson(route('app.pos.data', ['till' => $till->id]))->assertOk()->json();

        $this->assertSame('MAIN-T1', $data['till']['prefix']);
        $this->assertSame(1, $data['till']['last_sale_no']);
        $this->assertCount(2, $data['products']);
        $this->assertSame(2, collect($data['products'])->firstWhere('n', 'Oxford Shirt')['v'][0]['q']);
        $this->assertSame([$customer->id, 'Ayesha', '03001112233', 0], $data['customers'][0]);
        $this->assertSame('MAIN-T1-00001', $data['sales'][0]['n']);
        $this->assertSame($this->drawer->id, $data['settings']['cashAccountId']);
        $this->assertSame('Offline Garments', $data['settings']['receipt']['shop']);

        // Nothing changed: the catalogue and customers are not sent again; only newer sales come
        // (the window overlaps by a few seconds, so check a minute later).
        $this->travel(1)->minutes();
        $data = $this->getJson(route('app.pos.data', ['till' => $till->id]))->json();
        $again = $this->getJson(route('app.pos.data', ['till' => $till->id, 'products' => $data['products_hash'], 'customers' => $data['customers_hash'], 'sales_since' => $data['sales_since']]))->json();
        $this->assertNull($again['products']);
        $this->assertNull($again['customers']);
        $this->assertSame([], $again['sales']);
    }

    public function test_offline_sale_is_saved_with_the_till_number_and_flagged_when_stock_ran_out(): void
    {
        $at = now()->subHours(3)->startOfMinute();
        $op = $this->saleOp([
            'at' => $at->toIso8601String(),
            'lines' => [$this->line($this->shirt, 4, 2000)], // only 3 in stock
            'discount' => 0, 'tax_rate' => 0, 'total' => 8000,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 8000]],
        ]);

        $result = $this->sendToTill([$op], live: false)[0];

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $sale = Sale::query()->findOrFail($result['id']);
        $this->assertSame('MAIN-T1-00001', $sale->invoice_number);
        $this->assertTrue($sale->made_offline);
        $this->assertTrue($sale->sale_date->equalTo($at));
        $this->assertSame($this->till()->id, $sale->till_id);
        $this->assertSame(-1, $this->stock($this->shirt)); // saved anyway
        $this->assertSame('stock', $sale->review_flags[0]['code']);
        $this->assertTrue($sale->needsReview());
        $this->assertEquals(108000, (float) $this->drawer->fresh()->current_balance);

        // Sent again (connection dropped before the answer): saved once.
        $again = $this->sendToTill([$op], live: false)[0];
        $this->assertTrue($again['duplicate']);
        $this->assertSame(1, Sale::query()->count());
        $this->assertSame(1, $this->till()->fresh()->last_sale_no);
    }

    public function test_online_checkout_still_refuses_what_is_not_in_stock(): void
    {
        $result = $this->posCheckout(['items' => [$this->line($this->shirt, 4, 2000)], 'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 8000]]]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Not enough stock', $result['message']);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_customer_added_offline_is_created_or_matched_by_phone(): void
    {
        Customer::create(['name' => 'Bilal', 'phone' => '03214445566']);

        $new = ['kind' => 'customer', 'ref' => 'cust-new-0000000000001', 'name' => 'Sana', 'phone' => '0300 777 8888'];
        $known = ['kind' => 'customer', 'ref' => 'cust-old-0000000000001', 'name' => 'Bilal K', 'phone' => '03214445566'];
        $credit = $this->saleOp([
            'customer_ref' => $known['ref'],
            'lines' => [$this->line($this->chino, 1, 3000)], 'tax_rate' => 0, 'total' => 3000,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 1000]], // 2000 on account
        ]);

        [$a, $b, $c] = $this->sendToTill([$new, $known, $credit], live: false);

        $this->assertTrue($a['ok'] && ! $a['merged']);
        $this->assertSame('03007778888', Customer::query()->find($a['id'])->phone);
        $this->assertTrue($b['merged']);
        $this->assertSame(2, Customer::query()->count());

        $sale = Sale::query()->findOrFail($c['id']);
        $this->assertSame($b['id'], $sale->customer_id);
        $this->assertEquals(2000, (float) $sale->due_amount);
        $this->assertEquals(2000, (float) Customer::query()->find($b['id'])->current_balance);
        $this->assertContains('customer', array_column($sale->review_flags, 'code'));
    }

    public function test_return_and_exchange_made_offline_against_a_sale_made_offline(): void
    {
        $sale = $this->saleOp([
            'lines' => [$this->line($this->shirt, 2, 2000), $this->line($this->chino, 1, 3000)],
            'discount' => 700, 'tax_rate' => 0, 'total' => 6300,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 6300]],
        ]);
        // Return one shirt (line 0) as exchange credit: 2000 less its share of the bill discount (2000/7000 x 700 = 200).
        $return = $this->returnOp(['sale_ref' => $sale['ref'], 'items' => [['line' => 0, 'quantity' => 1]], 'method' => 'exchange', 'restock' => true, 'total' => 1800]);
        // ...spent on a chino; the customer pays the difference.
        $exchange = $this->saleOp([
            'exchange_ref' => $return['ref'],
            'lines' => [$this->line($this->chino, 1, 3000)], 'tax_rate' => 0, 'total' => 3000,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 1200]],
        ]);

        [$s, $r, $x] = $this->sendToTill([$sale, $return, $exchange], live: false);

        $this->assertTrue($r['ok'], $r['message'] ?? '');
        $this->assertSame('MAIN-T1-R00001', $r['number']);
        $this->assertEquals(1800, $r['total']);
        $this->assertTrue($r['pending_exchange']);

        $this->assertTrue($x['ok'], $x['message'] ?? '');
        $this->assertSame('MAIN-T1-00002', $x['number']);
        $this->assertSame('completed', SaleReturn::query()->find($r['id'])->status);
        $this->assertEquals(3000, (float) Sale::query()->find($x['id'])->paid_amount);
        $this->assertSame(2, $this->stock($this->shirt)); // 3 - 2 + 1 back
        $this->assertSame(3, $this->stock($this->chino));
        $this->assertTrue(SaleReturn::query()->find($r['id'])->made_offline);
    }

    public function test_a_change_waits_for_what_it_depends_on(): void
    {
        $orphan = $this->returnOp(['sale_ref' => 'never-sent-sale-00000001', 'items' => [['line' => 0, 'quantity' => 1]], 'method' => 'cash', 'account_id' => $this->drawer->id]);

        $result = $this->sendToTill([$orphan], live: false)[0];

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Waiting for the sale', $result['message']);
    }

    public function test_offline_sale_keeps_a_switched_off_account_payment_and_a_taken_number_gets_the_next(): void
    {
        $wallet = app(\App\Services\TenantProvisioner::class)->createAccount(['account_name' => 'EasyPaisa', 'account_type' => 'wallet', 'opening_balance' => 0]);
        $wallet->update(['status' => 'inactive']);

        // Number 1 of this till is already used (e.g. the till's data was restored from an old copy).
        $this->posCheckout(['items' => [$this->line($this->chino, 1, 3000)], 'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 3000]]]);
        $this->tillSales = 0;

        $result = $this->sendToTill([$this->saleOp([
            'lines' => [$this->line($this->chino, 1, 3000)], 'tax_rate' => 0, 'total' => 3000,
            'payments' => [['payment_account_id' => $wallet->id, 'amount' => 3000]],
        ])], live: false)[0];

        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertSame('MAIN-T1-00002', $result['number']);
        $codes = array_column($result['flags'], 'code');
        $this->assertContains('renumbered', $codes);
        $this->assertContains('account', $codes);
        $this->assertEquals(106000, (float) $this->drawer->fresh()->current_balance);
    }

    public function test_offline_bundle_lines_keep_their_deal_and_return_as_a_set(): void
    {
        $deal = Deal::create(['name' => 'Shirt + Chino', 'type' => 'bundle', 'price' => 4500, 'channel' => 'both']);
        $deal->parts()->create(['quantity' => 1, 'product_ids' => [$this->shirt->product_id], 'sort' => 0]);
        $deal->parts()->create(['quantity' => 1, 'product_ids' => [$this->chino->product_id], 'sort' => 1]);
        $tag = ['deal_id' => $deal->id, 'deal_group' => 1, 'deal_name' => $deal->name];

        // As pos-offline.js prices the set: 500 saving spread 2:3 over the pieces.
        $result = $this->sendToTill([$this->saleOp([
            'lines' => [$this->line($this->shirt, 1, 2000, 200, $tag), $this->line($this->chino, 1, 3000, 300, $tag)],
            'tax_rate' => 0, 'total' => 4500,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 4500]],
        ])], live: false)[0];

        $sale = Sale::query()->with('items')->findOrFail($result['id']);
        $this->assertEquals(4500, (float) $sale->total_amount);
        $this->assertSame([], $result['flags']);
        $this->assertSame([1], $sale->items->pluck('deal_group')->unique()->values()->all());

        $half = $this->sendToTill([$this->returnOp(['sale_id' => $sale->id, 'items' => [['item_id' => $sale->items->first()->id, 'quantity' => 1]], 'method' => 'cash', 'account_id' => $this->drawer->id])], live: false)[0];
        $this->assertFalse($half['ok']);
        $this->assertStringContainsString('was sold as a deal', $half['message']);
    }

    public function test_managers_review_flagged_offline_sales(): void
    {
        $result = $this->sendToTill([$this->saleOp([
            'lines' => [$this->line($this->shirt, 5, 2000)], 'tax_rate' => 0, 'total' => 10000,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => 10000]],
        ])], live: false)[0];

        $this->get(route('app.dashboard'))->assertOk()->assertSee('offline sale or return needs checking', false);
        $this->get(route('app.sales.index', ['till' => 'review']))->assertOk()->assertSee('MAIN-T1-00001')->assertSee('Offline');
        $this->get(route('app.sales.show', $result['id']))->assertOk()->assertSee('Made offline on Till 1')->assertSee('only 3 in stock');

        Volt::test('app.sales.show', ['sale' => Sale::query()->find($result['id'])])->call('markReviewed');
        $this->assertFalse(Sale::query()->find($result['id'])->needsReview());
        $this->get(route('app.dashboard'))->assertDontSee('needs checking');
    }

    public function test_owner_names_and_retires_tills(): void
    {
        $till = $this->till();

        $this->get(route('app.tills'))->assertOk()->assertSee('Till 1')->assertSee('MAIN-T1-00001');

        Volt::test('app.tills')->call('edit', $till->id)->set('name', 'Front counter')->call('save')->call('retire', $till->id);

        $till->refresh();
        $this->assertSame('Front counter', $till->label);
        $this->assertTrue($till->isRetired());

        $cashier = User::create(['name' => 'Till', 'email' => 'till2@offline.test', 'password' => 'password', 'role' => 'cashier', 'branch_id' => $this->main->id]);
        $this->actingAs($cashier, 'web')->get(route('app.tills'))->assertForbidden();
    }

    public function test_the_pos_page_carries_what_the_offline_till_needs(): void
    {
        $this->get(route('app.pos'))->assertOk()
            ->assertSee('pos-offline.js')
            ->assertSee('pos-sw.js')
            ->assertSee('Till &amp; sync', false);

        $config = Volt::test('app.pos')->viewData('config');
        $this->assertSame($this->main->id, $config['branchId']);
        $this->assertSame(route('app.pos.sync'), $config['urls']['sync']);
        $this->assertSame(parse_url(route('app.pos'), PHP_URL_PATH), $config['urls']['scope']);
        $this->assertTrue(file_exists(public_path('pos-sw.js')));
    }
}
