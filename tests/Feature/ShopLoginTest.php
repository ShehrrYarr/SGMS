<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Support\StaffLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Livewire\Volt\Volt;
use Tests\Concerns\CreatesShop;
use Tests\TestCase;

/**
 * Every shop has its own staff sign-in page at /{shop}/admin, used by its
 * owner, managers and cashiers. There is no shared staff login.
 */
class ShopLoginTest extends TestCase
{
    use CreatesShop, RefreshDatabase;

    protected function signOut(): void
    {
        Auth::guard('web')->logout();
        tenancy()->setUser(null);
    }

    protected function signInOn(Tenant $shop, string $email, string $password = 'password')
    {
        $this->signOut();
        $this->enterShop($shop);

        return Volt::test('app.auth.login')->set('email', $email)->set('password', $password)->call('login');
    }

    public function test_each_shop_has_its_own_branded_staff_page(): void
    {
        $shop = $this->createShop('Lahore Linen House');
        $this->signOut();
        tenancy()->forget();

        $this->get(route('staff.login', $shop->slug))->assertOk()
            ->assertSee('Lahore Linen House')
            ->assertSee('Staff sign in')
            ->assertDontSee('Garments Inventory & POS'); // no SGMS marketing panel

        $this->get('/no-such-shop/admin')->assertNotFound();
        $this->get('/app/login')->assertNotFound();
        $this->assertSame(url('/'.$shop->slug.'/admin'), $shop->staffLoginUrl());
    }

    public function test_owner_and_cashier_sign_in_and_land_on_their_home(): void
    {
        $shop = $this->createShop('Sign In Garments');
        $cashier = User::create(['name' => 'Till', 'email' => 'till@signin.test', 'password' => 'password', 'role' => User::ROLE_CASHIER, 'branch_id' => $this->main->id]);

        $this->signInOn($shop, $this->owner->email)->assertHasNoErrors()->assertRedirect(route('app.dashboard'));
        $this->assertSame($shop->slug, Cookie::queued(StaffLogin::COOKIE)?->getValue());

        $this->signInOn($shop, $cashier->email)->assertHasNoErrors()->assertRedirect(route('app.pos'));
    }

    public function test_staff_of_another_shop_cannot_sign_in_on_this_page(): void
    {
        $a = $this->createShop('Shop A');
        $ownerA = $this->owner;
        $b = $this->createShop('Shop B');

        $this->signInOn($b, $ownerA->email)->assertHasErrors('email');
        $this->assertGuest('web');

        // Their own shop's page works.
        $this->signInOn($a, $ownerA->email)->assertHasNoErrors();
    }

    public function test_signed_out_staff_go_back_to_their_shop_page(): void
    {
        $shop = $this->createShop('Return Garments');
        $owner = $this->owner;

        // Sign out returns to the shop's own page.
        $this->actingAs($owner, 'web')->post(route('app.logout'))->assertRedirect($shop->staffLoginUrl());

        // An expired session goes to the shop this device used last, else the product home page.
        $this->signOut();
        tenancy()->forget();
        $this->get(route('app.dashboard'))->assertRedirect(route('landing'));
        $this->withCookie(StaffLogin::COOKIE, $shop->slug)->get(route('app.dashboard'))->assertRedirect($shop->staffLoginUrl());

        // Already signed in: the page sends staff straight in.
        $this->actingAs($owner, 'web')->get($shop->staffLoginUrl())->assertRedirect(route('app.dashboard'));
    }
}
