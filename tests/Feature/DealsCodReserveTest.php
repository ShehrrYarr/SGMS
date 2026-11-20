<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Deal;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Services\Store\Cart;
use App\Services\Store\OrderService;
use App\Services\TenantProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesShop;
use Tests\TestCase;

/**
 * Deals (POS + online), coupons by channel, the online stock reserve,
 * cash on delivery per product, and cashier access to the online desk.
 */
class DealsCodReserveTest extends TestCase
{
    use CreatesShop, RefreshDatabase;

    protected ProductVariant $polo;

    protected ProductVariant $jeans;

    protected ProductVariant $tee;

    protected Category $tees;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createShop('Deal Garments');
        Storage::fake('local');

        $this->tees = Category::create(['name' => 'Tees', 'slug' => 'tees']);
        $polo = $this->makeProduct('Pique Polo', 1799);
        $jeans = $this->makeProduct('Slim Jeans', 2499);
        $tee = app(ProductService::class)->create(['name' => 'Crew Tee', 'base_price' => 1000, 'base_cost' => 400, 'category_id' => $this->tees->id]);

        app(PurchaseService::class)->create([
            'branch_id' => $this->main->id,
            'vendor_id' => Vendor::create(['name' => 'Mills'])->id,
            'purchase_date' => today()->toDateString(),
            'total_lot_cost' => 10 * 700 + 10 * 900 + 10 * 400,
            'items' => [
                ['product_id' => $polo->id, 'color_id' => $this->colorId('Black'), 'size_id' => $this->sizeId('M'), 'quantity' => 10, 'cost_per_item' => 700, 'retail_price' => 1799],
                ['product_id' => $jeans->id, 'color_id' => $this->colorId('Black'), 'size_id' => $this->sizeId('M'), 'quantity' => 10, 'cost_per_item' => 900, 'retail_price' => 2499],
                ['product_id' => $tee->id, 'color_id' => $this->colorId('Black'), 'size_id' => $this->sizeId('M'), 'quantity' => 10, 'cost_per_item' => 400, 'retail_price' => 1000],
            ],
        ]);

        $variants = ProductVariant::query()->with('product')->get()->keyBy(fn ($v) => $v->product->name);
        $this->polo = $variants['Pique Polo'];
        $this->jeans = $variants['Slim Jeans'];
        $this->tee = $variants['Crew Tee'];

        $settings = $this->shop->settings ?? [];
        $settings['store'] = ['cod' => true, 'bank_accounts' => [$this->bank->id], 'delivery_fee' => 0];
        $this->shop->update(['settings' => $settings, 'store_enabled' => true]);
        $this->enterShop($this->shop->fresh());
    }

    protected function deal(array $attributes, array $parts): Deal
    {
        $deal = Deal::create($attributes);

        foreach ($parts as $i => $part) {
            $deal->parts()->create($part + ['sort' => $i]);
        }

        return $deal->load('parts');
    }

    protected function bundle(string $channel = 'both'): Deal
    {
        return $this->deal(['name' => 'Polo + Jeans', 'type' => 'bundle', 'price' => 2999, 'channel' => $channel], [
            ['quantity' => 1, 'product_ids' => [$this->polo->product_id]],
            ['quantity' => 1, 'product_ids' => [$this->jeans->product_id]],
        ]);
    }

    /** Ring up a POS sale through the real Volt component. */
    protected function ringUp(array $items, array $dealIds = [], ?string $coupon = null, float $pay = 0): array
    {
        return Volt::test('app.pos')->call('checkout', [
            'items' => collect($items)->map(fn ($qty, $variantId) => ['variant_id' => $variantId, 'quantity' => $qty, 'unit_price' => (float) ProductVariant::find($variantId)->retail_price, 'discount' => 0])->values()->all(),
            'deal_ids' => $dealIds,
            'coupon_code' => $coupon,
            'discount' => 0,
            'apply_tax' => false,
            'payments' => [['payment_account_id' => $this->drawer->id, 'amount' => $pay]],
        ])->effects['returns'][0];
    }

    protected function placeOnline(array $items, string $method = 'cod', ?UploadedFile $receipt = null): Order
    {
        $cart = app(Cart::class);

        foreach ($items as $variantId => $qty) {
            $cart->add($variantId, $qty);
        }

        return app(OrderService::class)->place([
            'name' => 'Zara', 'phone' => '0321 9998877', 'address' => 'House 1', 'city' => 'Lahore',
            'payment_method' => $method, 'payment_account_id' => $method === 'cod' ? null : $this->bank->id,
        ], null, $receipt);
    }

    /* POS deals ----------------------------------------------------------- */

    public function test_cashier_picked_bundle_prices_the_set_and_is_returned_whole(): void
    {
        $deal = $this->bundle();

        $result = $this->ringUp([$this->polo->id => 1, $this->jeans->id => 2], [$deal->id], pay: 2999 + 2499);
        $this->assertTrue($result['ok'], $result['message'] ?? '');

        $sale = Sale::query()->with('items')->findOrFail($result['sale']['id']);
        $this->assertEquals(5498, (float) $sale->total_amount);
        $inDeal = $sale->items->whereNotNull('deal_id');
        $this->assertCount(2, $inDeal);
        $this->assertEquals(2999, $inDeal->sum(fn ($i) => (float) $i->total_price));
        $this->assertSame(1, $inDeal->pluck('deal_group')->unique()->sole());
        $this->assertEquals(2499, (float) $sale->items->whereNull('deal_id')->sole()->total_price);

        // Only the whole bundle can come back, for what it was sold at.
        $jeansInDeal = $inDeal->firstWhere('product_variant_id', $this->jeans->id);
        $poloInDeal = $inDeal->firstWhere('product_variant_id', $this->polo->id);

        try {
            app(SaleReturnService::class)->create($sale, [$jeansInDeal->id => 1], 'cash', $this->drawer->id);
            $this->fail('Half a bundle was returned.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('was sold as a deal', $e->getMessage());
        }

        $return = app(SaleReturnService::class)->create($sale->fresh(), [$jeansInDeal->id => 1, $poloInDeal->id => 1], 'cash', $this->drawer->id);
        $this->assertEquals(2999, (float) $return->total_amount);

        // The jeans bought outside the deal return on their own at full price.
        $loose = $sale->items->whereNull('deal_id')->sole();
        $this->assertEquals(2499, (float) app(SaleReturnService::class)->create($sale->fresh(), [$loose->id => 1], 'cash', $this->drawer->id)->total_amount);
    }

    public function test_buy_two_get_one_repeats_and_respects_the_per_bill_limit(): void
    {
        $deal = $this->deal(['name' => 'Tees 2+1', 'type' => 'bxgy', 'buy_qty' => 2, 'get_qty' => 1], [['category_ids' => [$this->tees->id]]]);

        $result = $this->ringUp([$this->tee->id => 7], [$deal->id], pay: 5000);
        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $sale = Sale::query()->with('items')->findOrFail($result['sale']['id']);
        $this->assertEquals(5000, (float) $sale->total_amount); // 7 tees, 2 free
        $this->assertSame([1, 2], $sale->items->whereNotNull('deal_group')->pluck('deal_group')->unique()->sort()->values()->all());

        $deal->update(['max_per_bill' => 1]);
        $result = $this->ringUp([$this->tee->id => 3], [$deal->id], pay: 2000);
        $this->assertEquals(2000, $result['sale']['total']);
    }

    public function test_multi_buy_and_per_piece_discount(): void
    {
        $multi = $this->deal(['name' => 'Any 2 for 3,800', 'type' => 'multibuy', 'buy_qty' => 2, 'price' => 3800], [['product_ids' => [$this->polo->product_id, $this->jeans->product_id]]]);
        $result = $this->ringUp([$this->polo->id => 1, $this->jeans->id => 1], [$multi->id], pay: 3800);
        $this->assertEquals(3800, $result['sale']['total']);

        $off = $this->deal(['name' => '15% off tees', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 15], [['category_ids' => [$this->tees->id]]]);
        $result = $this->ringUp([$this->tee->id => 2], [$off->id], pay: 1700);
        $sale = Sale::query()->with('items')->findOrFail($result['sale']['id']);
        $this->assertEquals(1700, (float) $sale->total_amount);
        $this->assertNull($sale->items->sole()->deal_group); // per-piece deals don't bind items

        // ...so a single piece can be returned at its discounted price.
        $this->assertEquals(850, (float) app(SaleReturnService::class)->create($sale, [$sale->items->sole()->id => 1], 'cash', $this->drawer->id)->total_amount);
    }

    public function test_pos_refuses_online_only_or_ended_deals(): void
    {
        $online = $this->bundle('online');
        $result = $this->ringUp([$this->polo->id => 1, $this->jeans->id => 1], [$online->id], pay: 2999);
        $this->assertFalse($result['ok']);
        $this->assertSame(0, Sale::query()->count());

        $ended = $this->bundle();
        $ended->update(['expires_at' => today()->subDay()]);
        $this->assertFalse($this->ringUp([$this->polo->id => 1, $this->jeans->id => 1], [$ended->id], pay: 2999)['ok']);
    }

    public function test_pos_pricing_previews_every_live_deal(): void
    {
        $bundle = $this->bundle();
        $tees = $this->deal(['name' => 'Tees 2+1', 'type' => 'bxgy', 'buy_qty' => 2, 'get_qty' => 1], [['product_ids' => [$this->tee->product_id]]]);

        $res = Volt::test('app.pos')->call('pricing', [
            'items' => [
                ['variant_id' => $this->polo->id, 'quantity' => 1, 'unit_price' => 1799, 'discount' => 0],
                ['variant_id' => $this->jeans->id, 'quantity' => 1, 'unit_price' => 2499, 'discount' => 0],
            ],
            'deal_ids' => [$bundle->id],
            'coupon_code' => null,
        ])->effects['returns'][0];

        $this->assertEquals(1299, $res['saving']);
        $options = collect($res['options'])->keyBy('id');
        $this->assertEquals(1299, $options[$bundle->id]['saving']);
        $this->assertEquals(0, $options[$tees->id]['saving']);
    }

    /* Coupons by channel --------------------------------------------------- */

    public function test_coupons_work_where_they_are_allowed_and_skip_deal_items(): void
    {
        $bundle = $this->bundle();
        Coupon::create(['code' => 'TILL10', 'type' => 'percent', 'value' => 10, 'channel' => 'pos']);
        Coupon::create(['code' => 'WEB10', 'type' => 'percent', 'value' => 10, 'channel' => 'online']);

        // POS: 10% off the tee only (the bundle is already discounted).
        $result = $this->ringUp([$this->polo->id => 1, $this->jeans->id => 1, $this->tee->id => 1], [$bundle->id], 'TILL10', pay: 2999 + 900);
        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $sale = Sale::query()->findOrFail($result['sale']['id']);
        $this->assertEquals(100, (float) $sale->coupon_discount);
        $this->assertSame('TILL10', $sale->coupon_code);
        $this->assertSame(1, Coupon::query()->where('code', 'TILL10')->value('used_count'));

        // Returns give back what each line was really charged: the coupon only touched the tee.
        $items = $sale->items()->get();
        $bundleIds = $items->whereNotNull('deal_id')->pluck('id');
        $teeLine = $items->firstWhere('product_variant_id', $this->tee->id);
        $returns = app(SaleReturnService::class);
        $this->assertEquals(2999, (float) $returns->create($sale, $bundleIds->mapWithKeys(fn ($id) => [$id => 1])->all(), 'cash', $this->drawer->id)->total_amount);
        $this->assertEquals(900, (float) $returns->create($sale->fresh(), [$teeLine->id => 1], 'cash', $this->drawer->id)->total_amount);

        // An online-only code is refused at the till.
        $this->assertStringContainsString('only works in the online store', $this->ringUp([$this->tee->id => 1], [], 'WEB10', pay: 900)['message']);

        // Online: the POS code is refused, and a bag that is all deal gets nothing from a coupon.
        $cart = app(Cart::class);
        $cart->add($this->polo->id, 1);
        $cart->add($this->jeans->id, 1);
        $this->assertEquals(1299, $cart->summary()['deal_saving']);

        foreach (['TILL10' => 'only works in our shops', 'WEB10' => 'already in a deal'] as $code => $why) {
            try {
                $cart->applyCoupon($code);
                $this->fail("{$code} was accepted.");
            } catch (BusinessException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    /* Online deals --------------------------------------------------------- */

    public function test_online_bag_applies_the_best_deal_and_the_invoice_keeps_it(): void
    {
        $this->bundle();
        $this->deal(['name' => 'Rs. 100 off polos', 'type' => 'discount', 'discount_type' => 'fixed', 'discount_value' => 100], [['product_ids' => [$this->polo->product_id]]]);

        $order = $this->placeOnline([$this->polo->id => 1, $this->jeans->id => 1]);

        $this->assertEquals(4298, (float) $order->subtotal);
        $this->assertEquals(1299, (float) $order->deal_discount); // the bundle beats Rs. 100 off
        $this->assertEquals(2999, (float) $order->total);
        $this->assertSame(['Polo + Jeans'], $order->items->pluck('deal_name')->unique()->values()->all());

        app(OrderService::class)->confirm($order, $this->main->id);
        $sale = $order->fresh()->sale->load('items');
        $this->assertEquals(2999, (float) $sale->total_amount);
        $this->assertCount(2, $sale->items->where('deal_group', 1));
    }

    /* Online reserve -------------------------------------------------------- */

    public function test_online_reserve_holds_pieces_back_from_the_store(): void
    {
        $this->tee->update(['online_reserve' => 3]);
        $available = fn () => (int) ProductVariant::query()->withOnlineStock()->whereKey($this->tee->id)->value('available');

        $this->assertSame(7, $available()); // 10 in stock, 3 kept

        $cart = app(Cart::class);
        $this->assertSame(7, $cart->add($this->tee->id, 20)); // capped at what is sellable online

        // Sell 7 at the till: 3 left, all of them kept for the shop.
        $this->ringUp([$this->tee->id => 7], pay: 7000);
        $this->assertSame(0, max(0, $available()));
        $cart->clear();

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('sold out');
        $cart->add($this->tee->id, 1);
    }

    public function test_product_form_saves_the_reserve_and_cod_switch(): void
    {
        $product = Product::query()->findOrFail($this->tee->product_id);

        Volt::test('app.products.form', ['product' => $product])
            ->set("variants.{$this->tee->id}.online_reserve", 4)
            ->set('allow_cod', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(4, $this->tee->fresh()->online_reserve);
        $this->assertFalse($product->fresh()->allow_cod);

        // New colours/sizes start with the reserve typed in the generator.
        Volt::test('app.products.form', ['product' => $product->fresh()])
            ->set('genColors', [$this->colorId('White')])
            ->set('genSizes', [$this->sizeId('L')])
            ->set('genReserve', 2)
            ->call('save');

        $this->assertSame(2, ProductVariant::query()->where('product_id', $product->id)->where('color_id', $this->colorId('White'))->value('online_reserve'));
    }

    /* Cash on delivery per product ------------------------------------------ */

    public function test_products_without_cod_need_a_prepaid_order_with_a_receipt(): void
    {
        Product::query()->whereKey($this->tee->product_id)->update(['allow_cod' => false]);

        try {
            $this->placeOnline([$this->tee->id => 1, $this->polo->id => 1], 'cod');
            $this->fail('A product without cash on delivery was ordered cash on delivery.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('not available for Crew Tee', $e->getMessage());
        }

        try {
            app(OrderService::class)->place(['name' => 'Zara', 'phone' => '0321 9998877', 'address' => 'House 1', 'city' => 'Lahore', 'payment_method' => 'bank', 'payment_account_id' => $this->bank->id]);
            $this->fail('A prepaid order went through without a receipt.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('Upload the payment receipt', $e->getMessage());
        }

        $order = app(OrderService::class)->place(['name' => 'Zara', 'phone' => '0321 9998877', 'address' => 'House 1', 'city' => 'Lahore', 'payment_method' => 'bank', 'payment_account_id' => $this->bank->id], null, UploadedFile::fake()->image('receipt.png'));
        $this->assertSame('awaiting', $order->payment_status);
        Storage::disk(Order::PROOF_DISK)->assertExists($order->payment_proof);

        // Checkout hides cash on delivery for this bag.
        app(Cart::class)->add($this->tee->id, 1);
        $this->get(route('store.checkout', $this->shop->slug))->assertOk()
            ->assertSee('Cash on delivery is not available for Crew Tee')
            ->assertDontSee('Pay the courier in cash when your order arrives.');
    }

    /* Cashier on the online desk -------------------------------------------- */

    public function test_cashier_manages_deals_coupons_and_orders_of_their_own_branch(): void
    {
        $mall = app(TenantProvisioner::class)->createBranch(['name' => 'Mall', 'code' => 'MALL']);
        $cashier = User::create(['name' => 'Till', 'email' => 'till@deals.test', 'password' => 'password', 'role' => User::ROLE_CASHIER, 'branch_id' => $this->main->id]);
        $mallCashier = User::create(['name' => 'Mall Till', 'email' => 'mall@deals.test', 'password' => 'password', 'role' => User::ROLE_CASHIER, 'branch_id' => $mall->id]);

        $order = $this->placeOnline([$this->tee->id => 1]);
        $other = $this->placeOnline([$this->tee->id => 1]);

        $this->actingAs($cashier, 'web');
        tenancy()->setUser($cashier);

        foreach (['app.deals', 'app.coupons', 'app.orders.index'] as $route) {
            $this->get(route($route))->assertOk();
        }
        $this->get(route('app.reviews'))->assertForbidden();

        // Create a deal and a coupon; who did it is recorded.
        Volt::test('app.deals')
            ->set('form.type', 'bxgy')->set('form.name', 'Tees 2+1')->set('form.buy_qty', 2)->set('form.get_qty', 1)
            ->call('toggleCategory', 0, $this->tees->id)
            ->call('save')->assertHasNoErrors();
        $this->assertSame($cashier->id, Deal::query()->where('name', 'Tees 2+1')->value('created_by'));

        Volt::test('app.coupons')->call('create')->set('form.code', 'till50')->set('form.type', 'fixed')->set('form.value', 50)->set('form.channel', 'pos')->call('save')->assertHasNoErrors();
        $this->assertSame($cashier->id, Coupon::query()->where('code', 'TILL50')->value('created_by'));

        // Confirm from their own branch only.
        try {
            app(OrderService::class)->confirm($order, $mall->id);
            $this->fail('A cashier shipped from another branch.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('cannot ship from that branch', $e->getMessage());
        }

        app(OrderService::class)->confirm($order, $this->main->id);
        app(OrderService::class)->ship($order->fresh(), 'TCS', '123');

        // A cashier of another branch can't touch it, or even open it.
        Auth::guard('web')->setUser($mallCashier);
        tenancy()->setUser($mallCashier);
        $this->get(route('app.orders.show', $order))->assertForbidden();
        $this->get(route('app.orders.show', $other))->assertOk(); // still new: any branch may take it

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('ships from another branch');
        app(OrderService::class)->deliver($order->fresh(), null);
    }
}
