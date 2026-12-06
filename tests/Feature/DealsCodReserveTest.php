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
use App\Services\Pos\PosCatalog;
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
use Tests\Concerns\UsesTill;
use Tests\TestCase;

/**
 * Deals (POS cards + online), online-only coupons, the online stock reserve,
 * cash on delivery per product, and cashier access to the online desk.
 */
class DealsCodReserveTest extends TestCase
{
    use CreatesShop, RefreshDatabase, UsesTill;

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

    /**
     * Ring up a POS sale the way the till does when it is online.
     *
     * @param  array<int,int>  $items  variant id => quantity (loose lines)
     * @param  array<int, array{0: Deal, 1: array<int,int>, 2?: int}>  $sets  [deal, piece variant ids, sets]
     */
    protected function ringUp(array $items, array $sets = [], float $pay = 0): array
    {
        return $this->posCheckout([
            'items' => collect($items)->map(fn ($qty, $variantId) => ['variant_id' => $variantId, 'quantity' => $qty, 'unit_price' => (float) ProductVariant::find($variantId)->retail_price, 'discount' => 0])->values()->all(),
            'deal_sets' => array_map(fn ($set) => ['deal_id' => $set[0]->id, 'pieces' => $set[1], 'qty' => $set[2] ?? 1], $sets),
            'discount' => 0,
            'apply_tax' => false,
            'payments' => $pay > 0 ? [['payment_account_id' => $this->drawer->id, 'amount' => $pay]] : [],
        ]);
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

    /* POS deal cards -------------------------------------------------------- */

    public function test_deal_card_set_is_priced_as_a_set_and_returned_whole(): void
    {
        $deal = $this->bundle();

        // One combo set (two sets of it) plus a pair of jeans at full price.
        $result = $this->ringUp([$this->jeans->id => 1], [[$deal, [$this->polo->id, $this->jeans->id], 2]], pay: 2 * 2999 + 2499);
        $this->assertTrue($result['ok'], $result['message'] ?? '');

        $sale = Sale::query()->with('items')->findOrFail($result['sale']['id']);
        $this->assertEquals(8497, (float) $sale->total_amount);
        $inDeal = $sale->items->whereNotNull('deal_id');
        $this->assertCount(4, $inDeal);
        $this->assertSame([1, 2], $inDeal->pluck('deal_group')->unique()->sort()->values()->all());
        $this->assertEquals(2999, $inDeal->where('deal_group', 1)->sum(fn ($i) => (float) $i->total_price));

        // Only a whole set can come back, for what it was sold at.
        $set = $inDeal->where('deal_group', 1);
        $jeansInSet = $set->firstWhere('product_variant_id', $this->jeans->id);

        try {
            app(SaleReturnService::class)->create($sale, [$jeansInSet->id => 1], 'cash', $this->drawer->id);
            $this->fail('Half a bundle was returned.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('was sold as a deal', $e->getMessage());
        }

        $return = app(SaleReturnService::class)->create($sale->fresh(), $set->mapWithKeys(fn ($i) => [$i->id => $i->quantity])->all(), 'cash', $this->drawer->id);
        $this->assertEquals(2999, (float) $return->total_amount);

        // The jeans bought outside the deal return on their own at full price.
        $loose = $sale->items->whereNull('deal_id')->sole();
        $this->assertEquals(2499, (float) app(SaleReturnService::class)->create($sale->fresh(), [$loose->id => 1], 'cash', $this->drawer->id)->total_amount);
    }

    public function test_buy_x_get_y_and_multi_buy_sets(): void
    {
        $tees = $this->deal(['name' => 'Tees 2+1', 'type' => 'bxgy', 'buy_qty' => 2, 'get_qty' => 1, 'max_per_bill' => 2], [['category_ids' => [$this->tees->id]]]);

        $result = $this->ringUp([], [[$tees, [$this->tee->id, $this->tee->id, $this->tee->id], 2]], pay: 4000);
        $this->assertTrue($result['ok'], $result['message'] ?? '');
        $this->assertEquals(4000, $result['sale']['total']); // 6 tees, 2 free

        // The limit per bill counts every set of the deal.
        $over = $this->ringUp([], [[$tees, [$this->tee->id, $this->tee->id, $this->tee->id], 3]], pay: 6000);
        $this->assertFalse($over['ok']);
        $this->assertStringContainsString('2 times per bill', $over['message']);

        // A piece that isn't part of the deal, or a set with a piece missing, is refused.
        $this->assertStringContainsString('is not part of', $this->ringUp([], [[$tees, [$this->tee->id, $this->tee->id, $this->polo->id]]], pay: 2799)['message']);
        $this->assertStringContainsString('Pick every piece', $this->ringUp([], [[$tees, [$this->tee->id, $this->tee->id]]], pay: 2000)['message']);

        $multi = $this->deal(['name' => 'Any 2 for 3,800', 'type' => 'multibuy', 'buy_qty' => 2, 'price' => 3800], [['product_ids' => [$this->polo->product_id, $this->jeans->product_id]]]);
        $result = $this->ringUp([], [[$multi, [$this->polo->id, $this->jeans->id]]], pay: 3800);
        $this->assertEquals(3800, $result['sale']['total']);
    }

    public function test_percent_off_deals_apply_by_themselves_at_the_pos(): void
    {
        $this->deal(['name' => '15% off tees', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 15], [['category_ids' => [$this->tees->id]]]);

        // The till gets the rule to price bills by itself (pos-offline.js, same maths as DealEngine).
        $rule = collect(app(PosCatalog::class)->autoDeals())->sole();
        $this->assertTrue($rule['percent']);
        $this->assertEquals(15, $rule['value']);
        $this->assertSame([$this->tee->product_id], $rule['products']);

        $result = $this->ringUp([$this->tee->id => 2], pay: 1700);
        $sale = Sale::query()->with('items')->findOrFail($result['sale']['id']);
        $this->assertEquals(1700, (float) $sale->total_amount);
        $this->assertNull($sale->items->sole()->deal_group); // per-piece deals don't bind items

        // ...so a single piece can be returned at its discounted price.
        $this->assertEquals(850, (float) app(SaleReturnService::class)->create($sale, [$sale->items->sole()->id => 1], 'cash', $this->drawer->id)->total_amount);
    }

    public function test_pos_refuses_online_only_or_ended_deals(): void
    {
        $online = $this->bundle('online');
        $result = $this->ringUp([], [[$online, [$this->polo->id, $this->jeans->id]]], pay: 2999);
        $this->assertFalse($result['ok']);
        $this->assertSame(0, Sale::query()->count());

        $ended = $this->bundle();
        $ended->update(['expires_at' => today()->subDay()]);
        $this->assertFalse($this->ringUp([], [[$ended, [$this->polo->id, $this->jeans->id]]], pay: 2999)['ok']);
    }

    public function test_pos_lists_set_deals_as_cards_with_one_step_per_piece(): void
    {
        $bundle = $this->bundle();
        $this->deal(['name' => 'Tees 2+1', 'type' => 'bxgy', 'buy_qty' => 2, 'get_qty' => 1], [['category_ids' => [$this->tees->id]]]);
        $this->deal(['name' => '15% off tees', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 15], [['category_ids' => [$this->tees->id]]]);

        $config = Volt::test('app.pos')->viewData('config');
        $cards = collect($config['deals'])->keyBy('name');

        $this->assertSame(['Polo + Jeans', 'Tees 2+1'], $cards->keys()->sort()->values()->all()); // % off is not a card
        $this->assertSame(1, $config['autoDealCount']);
        $this->assertSame([[$this->polo->product_id], [$this->jeans->product_id]], array_column($cards['Polo + Jeans']['steps'], 'products'));
        $this->assertCount(3, $cards['Tees 2+1']['steps']);
        $this->assertSame('any Tees', $cards['Tees 2+1']['steps'][0]['hint']);
        $this->assertSame([$this->tee->product_id], $cards['Tees 2+1']['steps'][0]['products']);
        $this->assertEquals(2999, $cards['Polo + Jeans']['price']);
        $this->assertSame($bundle->id, $cards['Polo + Jeans']['id']);
    }

    /* Coupons: online store only ------------------------------------------- */

    public function test_coupons_are_online_only_and_skip_deal_items(): void
    {
        $this->bundle();
        Coupon::create(['code' => 'WEB10', 'type' => 'percent', 'value' => 10]);

        // A bag that is all deal gets nothing from a coupon.
        $cart = app(Cart::class);
        $cart->add($this->polo->id, 1);
        $cart->add($this->jeans->id, 1);
        $this->assertEquals(1299, $cart->summary()['deal_saving']);

        try {
            $cart->applyCoupon('WEB10');
            $this->fail('A coupon discounted deal items.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('already in a deal', $e->getMessage());
        }

        // With a tee outside the deal, the coupon takes 10% off the tee only.
        $cart->add($this->tee->id, 1);
        $cart->applyCoupon('WEB10');
        $order = app(OrderService::class)->place(['name' => 'Zara', 'phone' => '0321 9998877', 'address' => 'House 1', 'city' => 'Lahore', 'payment_method' => 'cod']);
        $this->assertEquals(100, (float) $order->discount);
        $this->assertEquals(2999 + 900, (float) $order->total);

        // On the invoice, returns give back what each line was really charged.
        app(OrderService::class)->confirm($order, $this->main->id);
        $sale = $order->fresh()->sale;
        $this->assertSame('WEB10', $sale->coupon_code);
        $items = $sale->items()->get();
        $returns = app(SaleReturnService::class);
        $this->assertEquals(2999, (float) $returns->create($sale, $items->whereNotNull('deal_id')->mapWithKeys(fn ($i) => [$i->id => 1])->all(), 'ledger')->total_amount);
        $this->assertEquals(900, (float) $returns->create($sale->fresh(), [$items->firstWhere('product_variant_id', $this->tee->id)->id => 1], 'ledger')->total_amount);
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

        Volt::test('app.coupons')->call('create')->set('form.code', 'till50')->set('form.type', 'fixed')->set('form.value', 50)->call('save')->assertHasNoErrors();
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
