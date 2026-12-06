<?php

use App\Models\Branch;
use App\Models\SaleReturn;
use App\Services\Pos\PosCatalog;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * The POS terminal. This component only renders the page; the till works
 * from data it keeps on the device (public/js/pos.js + pos-offline.js) and
 * talks to PosController, so it keeps selling with no internet and sends
 * what it sold when the connection is back.
 */
new #[Layout('layouts.pos')] #[Title('POS Terminal')] class extends Component {
    #[Locked]
    public int $branchId;

    #[Locked]
    public ?int $exchangeId = null;

    public function mount(): void
    {
        $context = tenancy();
        $requested = (int) request()->query('branch');
        $this->branchId = $requested && $context->canAccessBranch($requested) ? $requested : (int) $context->operationalBranchId();
        abort_unless($this->branchId, 403, 'No branch is assigned to your account.');

        if ($exchange = request()->integer('exchange')) {
            $return = SaleReturn::query()->find($exchange);

            if ($return?->isPendingExchange() && $context->canAccessBranch($return->branch_id)) {
                $this->exchangeId = $return->id;
                $this->branchId = $return->branch_id;
            }
        }
    }

    public function with(PosCatalog $catalog): array
    {
        $tenant = tenant();
        $user = auth('web')->user();
        $branch = Branch::query()->findOrFail($this->branchId);
        $exchange = $this->exchangeId ? SaleReturn::query()->with('customer', 'sale')->find($this->exchangeId) : null;
        $settings = $catalog->settings($branch, $user);

        return [
            'branch' => $branch,
            'branches' => $user->isOwner() ? tenancy()->branches() : collect(),
            'user' => $user,
            'config' => [
                ...$settings,
                'autoDealCount' => count($settings['autoDeals']),
                'tenantId' => $tenant->id,
                'branchId' => $branch->id,
                'storageKey' => 'sgms-pos-'.$tenant->id.'-'.$branch->id,
                'user' => ['id' => $user->id, 'name' => $user->name, 'manager' => $user->canManage()],
                'urls' => [
                    'till' => route('app.pos.till'),
                    'data' => route('app.pos.data'),
                    'sync' => route('app.pos.sync'),
                    'lookup' => route('app.pos.lookup'),
                    'invoice' => route('app.pos.invoice'),
                    'page' => route('app.pos'),
                    'worker' => asset('pos-sw.js'),
                    'scope' => parse_url(route('app.pos'), PHP_URL_PATH),
                    'saleShow' => route('app.sales.show', ['sale' => '__ID__']),
                    'receipt' => route('app.sales.receipt', ['sale' => '__ID__']),
                    'login' => tenant()->staffLoginUrl(),
                ],
                'exchange' => $exchange ? [
                    'id' => $exchange->id,
                    'ref' => null,
                    'number' => $exchange->return_number,
                    'credit' => $exchange->exchange_credit,
                    'customer' => $exchange->customer ? $catalog->customerPayload($exchange->customer) : null,
                ] : null,
            ],
        ];
    }
}; ?>

<div class="d-flex flex-column h-100" style="min-height: 0; flex: 1" x-data="posTerminal(@js($config))">
    {{-- ================= Top bar ================= --}}
    <header class="pos-topbar">
        <a href="{{ route('app.dashboard') }}" class="btn btn-light-light icon-btn" title="Back to dashboard"><i class="ri-arrow-left-line"></i></a>
        <span class="sgms-brand d-none d-md-inline-flex">
            <span class="sgms-brand-icon"><i class="ri-shopping-cart-2-fill"></i></span>
            <span class="sgms-brand-text">{{ tenant()->name }}<small>{{ $branch->name }}</small></span>
        </span>

        @if ($branches->count() > 1)
            <div class="dropdown">
                <button class="btn btn-sm btn-light-primary d-inline-flex align-items-center gap-1" data-bs-toggle="dropdown">
                    <i class="ri-store-2-line"></i><span class="d-md-none">{{ $branch->code }}</span><i class="ri-arrow-down-s-line"></i>
                </button>
                <div class="dropdown-menu">
                    @foreach ($branches as $b)
                        <a href="{{ route('app.pos', ['branch' => $b->id]) }}" class="dropdown-item {{ $b->id === $branch->id ? 'active' : '' }}">{{ $b->name }}</a>
                    @endforeach
                </div>
            </div>
        @else
            <span class="badge bg-light text-body border d-md-none">{{ $branch->code }}</span>
        @endif

        <div class="ms-auto d-flex align-items-center gap-1">
            <span class="d-none d-xl-inline text-muted small me-2"><kbd>F2</kbd> search · <kbd>F9</kbd> pay</span>
            <button type="button" class="pos-net" :class="netClass" x-on:click="syncOpen = true" :title="online ? 'Updated ' + ago(dataAt) : 'Offline since ' + ago(lastContact)">
                <i :class="syncing || refreshing ? 'ri-refresh-line ri-spin' : (online && !signedOut ? 'ri-wifi-line' : 'ri-wifi-off-line')"></i>
                <span class="d-none d-sm-inline" x-text="netLabel"></span>
                <span class="pos-net-count" x-show="queue.length" x-text="queue.length" x-cloak></span>
            </button>
            <button type="button" class="btn btn-light-info btn-sm" x-on:click="openReturn()" title="Return / refund / exchange">
                <i class="ri-arrow-go-back-line"></i><span class="d-none d-sm-inline ms-1">Return</span>
            </button>
            <button type="button" class="btn btn-light-warning btn-sm position-relative" x-on:click="heldOpen = true" title="Held carts">
                <i class="ri-pause-circle-line"></i><span class="d-none d-sm-inline ms-1">Held</span>
                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-warning" x-show="held.length" x-text="held.length"></span>
            </button>
            <button type="button" class="btn icon-btn btn-text-primary rounded-circle" x-on:click="refresh(true)" title="Refresh products and stock"><i class="ri-download-cloud-2-line"></i></button>
            <button type="button" class="btn icon-btn btn-text-primary rounded-circle d-none d-sm-inline-flex" data-sgms-fullscreen title="Fullscreen"><i class="ri-fullscreen-line"></i></button>
            <button type="button" class="btn icon-btn btn-text-primary rounded-circle" data-sgms-theme-toggle title="Theme"><i class="ri-contrast-2-line"></i></button>
            <div class="dropdown">
                <button class="btn profile-btn shadow-none px-1" data-bs-toggle="dropdown">
                    <span class="avatar avatar-sm avatar-item avatar-title bg-primary-subtle text-primary rounded-circle fw-semibold">{{ $user->initials }}</span>
                </button>
                <div class="dropdown-menu dropdown-menu-end">
                    <div class="px-3 py-2"><div class="fw-semibold">{{ $user->name }}</div><small class="text-muted">{{ $user->role_label }}</small></div>
                    <div class="dropdown-divider"></div>
                    <a class="dropdown-item" href="{{ route('app.sales.index') }}"><i class="ri-file-list-3-line me-2"></i>Today's sales</a>
                    <button type="button" class="dropdown-item" x-on:click="openReturn()"><i class="ri-arrow-go-back-line me-2"></i>Return / exchange</button>
                    <button type="button" class="dropdown-item" x-on:click="syncOpen = true"><i class="ri-wifi-line me-2"></i>Till &amp; sync</button>
                    <div class="dropdown-divider"></div>
                    <form method="POST" action="{{ route('app.logout') }}" x-on:submit="guardLogout($event)">@csrf<button class="dropdown-item text-danger"><i class="ri-logout-box-r-line me-2"></i>Sign out</button></form>
                </div>
            </div>
        </div>
    </header>

    {{-- Offline notices --}}
    <div class="pos-notice is-warn" x-show="signedOut" x-cloak>
        <i class="ri-lock-line"></i>
        <span class="flex-grow-1">You are signed out. Sales stay on this till<span x-show="queue.length"> (<b x-text="queue.length"></b> waiting)</span> and are sent once you sign in again.</span>
        <a :href="config.urls.login" class="btn btn-sm btn-warning">Sign in</a>
    </div>
    <div class="pos-notice is-off" x-show="!online && !signedOut" x-cloak>
        <i class="ri-wifi-off-line"></i>
        <span class="flex-grow-1">
            <b>Offline.</b> Selling from the copy on this till<span x-show="dataAt"> (updated <span x-text="ago(dataAt)"></span>)</span>.
            <span x-show="queue.length"><b x-text="queue.length"></b> waiting to be sent.</span>
            <span class="fw-semibold" x-show="stale">Not synced for over 24 hours: prices and stock may be out of date.</span>
            <span class="fw-semibold d-block" x-show="!canReopen">Keep this page open: don't refresh, close the browser or shut down until the internet is back. This device can't reopen the POS without internet.</span>
        </span>
    </div>
    <div class="pos-notice is-error" x-show="noTill" x-cloak>
        <i class="ri-error-warning-line"></i>
        <span class="flex-grow-1">This device is not set up as a till yet. Connect it to the internet and open the POS once; after that it can sell offline.</span>
    </div>

    <div class="pos-shell">
        {{-- ================= Catalogue ================= --}}
        <section class="pos-catalog">
            <div class="pos-toolbar">
                <div class="d-flex gap-2">
                    <div class="pos-search flex-grow-1">
                        <i class="ri-barcode-box-line"></i>
                        <input x-ref="search" type="search" class="form-control" x-model="query" x-on:keydown.enter.prevent="submitSearch()"
                               placeholder="Scan barcode or search name / SKU…" autocomplete="off" autofocus>
                    </div>
                    <button type="button" class="btn btn-light position-relative px-3" x-on:click="showFilters = !showFilters" :class="{ 'btn-light-primary': showFilters || activeFilterCount }" title="Filters">
                        <i class="ri-equalizer-line fs-5"></i>
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-primary" x-show="activeFilterCount" x-text="activeFilterCount"></span>
                    </button>
                </div>

                <div class="chip-row">
                    <button type="button" class="chip" :class="{ active: !category }" x-on:click="category = null">All</button>
                    <template x-if="config.deals.length">
                        <button type="button" class="chip chip-deals" :class="{ active: category === 'deals' }" x-on:click="category = category === 'deals' ? null : 'deals'"><i class="ri-gift-line"></i>Deals</button>
                    </template>
                    <template x-for="c in config.categories" :key="c.id">
                        <button type="button" class="chip" :class="{ active: category === c.id }" x-on:click="category = category === c.id ? null : c.id" x-text="c.name"></button>
                    </template>
                </div>

                <div x-show="showFilters" x-collapse x-cloak>
                    <div class="chip-row">
                        <span class="small text-muted align-self-center me-1">Colour</span>
                        <template x-for="c in config.colors" :key="c.id">
                            <button type="button" class="chip chip-sm" :class="{ active: colorId === c.id }" x-on:click="colorId = colorId === c.id ? null : c.id">
                                <span class="color-dot" :style="'background:' + c.hex_code"></span><span x-text="c.name"></span>
                            </button>
                        </template>
                    </div>
                    <div class="chip-row">
                        <span class="small text-muted align-self-center me-1">Size</span>
                        <template x-for="s in config.sizes" :key="s.id">
                            <button type="button" class="chip chip-sm" :class="{ active: sizeId === s.id }" x-on:click="sizeId = sizeId === s.id ? null : s.id" x-text="s.code"></button>
                        </template>
                        <button type="button" class="chip chip-sm" :class="{ active: inStockOnly }" x-on:click="inStockOnly = !inStockOnly"><i class="ri-checkbox-circle-line"></i>In stock</button>
                        <button type="button" class="chip chip-sm" x-show="activeFilterCount" x-on:click="colorId = null; sizeId = null; inStockOnly = false"><i class="ri-close-line"></i>Clear</button>
                    </div>
                </div>
            </div>

            <div class="pos-grid-wrap">
                <div class="pos-grid" x-show="loading">
                    <template x-for="i in 12" :key="i"><div class="pos-product placeholder-glow"><div class="pos-thumb placeholder"></div><div class="info"><span class="placeholder col-9"></span><span class="placeholder col-5"></span></div></div></template>
                </div>

                <div class="pos-grid" x-show="!loading" x-cloak>
                    <template x-for="d in visibleDeals" :key="'deal' + d.id">
                        <button type="button" class="pos-product pos-deal" :class="{ 'is-out': !dealAvailable(d) }" x-on:click="openDeal(d)">
                            <div class="pos-thumb">
                                <template x-if="dealImage(d)"><img :src="dealImage(d)" :alt="d.name" loading="lazy"></template>
                                <template x-if="!dealImage(d)"><span class="initials"><i class="ri-gift-line"></i></span></template>
                                <span class="badge deal-badge"><i class="ri-gift-line me-1"></i>Deal</span>
                                <span class="badge stock-badge bg-light text-body" x-text="d.steps.length + ' pcs'"></span>
                            </div>
                            <div class="info">
                                <div class="name text-truncate-2" x-text="d.name"></div>
                                <div class="d-flex flex-wrap justify-content-between align-items-baseline column-gap-2 mt-1">
                                    <span class="price text-nowrap text-success" x-text="dealPriceLabel(d)"></span>
                                    <small class="text-muted" x-text="dealAvailable(d) ? 'Tap to build' : 'Out of stock'"></small>
                                </div>
                            </div>
                        </button>
                    </template>
                    <template x-for="p in visible" :key="p.id">
                        <button type="button" class="pos-product" :class="{ 'is-out': stockOf(p) <= 0 }" x-on:click="openProduct(p)">
                            <div class="pos-thumb">
                                <template x-if="p.img"><img :src="p.img" :alt="p.n" loading="lazy"></template>
                                <template x-if="!p.img"><span class="initials" x-text="initials(p.n)"></span></template>
                                <span class="badge stock-badge" :class="stockOf(p) > 0 ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'" x-text="stockOf(p) > 0 ? stockOf(p) + ' pcs' : 'Out'"></span>
                            </div>
                            <div class="info">
                                <div class="name text-truncate-2" x-text="p.n"></div>
                                <div class="d-flex flex-wrap justify-content-between align-items-baseline column-gap-2 mt-1">
                                    <span class="price text-nowrap" x-text="priceLabel(p)"></span>
                                    <small class="text-muted" x-text="p.v.length > 1 ? p.v.length + ' variants' : ''"></small>
                                </div>
                            </div>
                        </button>
                    </template>
                </div>

                <div x-show="!loading && filtered.length === 0 && visibleDeals.length === 0" x-cloak>
                    <x-empty-state icon="ri-search-eye-line" title="No products match">
                        <div class="small mt-1">Press <kbd>Enter</kbd> to look up a barcode on the server.</div>
                    </x-empty-state>
                </div>

                <div class="text-center my-3" x-show="filtered.length > limit" x-cloak>
                    <button type="button" class="btn btn-light-primary" x-on:click="limit += 60">Show more (<span x-text="filtered.length - limit"></span>)</button>
                </div>
            </div>
        </section>

        {{-- ================= Cart ================= --}}
        <div class="pos-cart-backdrop d-lg-none" x-show="cartOpen" x-transition.opacity x-on:click="cartOpen = false" x-cloak></div>
        <aside class="pos-cart" :class="{ open: cartOpen }">
            <div class="pos-cart-head">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <h6 class="mb-0 fw-semibold flex-grow-1">Current sale <span class="badge bg-primary-subtle text-primary ms-1" x-text="itemCount + ' items'"></span></h6>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Price list">
                        <button type="button" class="btn" :class="priceMode === 'retail' ? 'btn-primary' : 'btn-light'" x-on:click="setPriceMode('retail')">Retail</button>
                        <button type="button" class="btn" :class="priceMode === 'wholesale' ? 'btn-primary' : 'btn-light'" x-on:click="setPriceMode('wholesale')">Wholesale</button>
                    </div>
                    <button type="button" class="btn btn-sm btn-light d-lg-none" x-on:click="cartOpen = false"><i class="ri-close-line"></i></button>
                </div>

                <template x-if="exchange">
                    <div class="alert alert-info py-2 px-3 mb-2 small d-flex align-items-center gap-2">
                        <i class="ri-exchange-line fs-5"></i>
                        <div class="flex-grow-1">Exchange <b x-text="exchange.number"></b> — credit <b x-text="money(exchange.credit)"></b></div>
                        <button type="button" class="btn btn-sm p-0 text-info" x-on:click="dropExchange()" title="Remove the credit from this bill"><i class="ri-close-line"></i></button>
                    </div>
                </template>

                {{-- Customer selector --}}
                <div class="position-relative" x-on:click.outside="customerOpen = false">
                    <div class="d-flex align-items-center gap-2 border rounded-3 p-2 cursor-pointer" x-on:click="openCustomerSearch()">
                        <span class="avatar avatar-sm avatar-item avatar-title rounded-circle" :class="customer ? 'bg-primary text-white' : 'bg-light text-muted'"><i class="ri-user-3-line"></i></span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="fw-semibold text-truncate" x-text="customer ? customer.label : 'Walk-in Customer'"></div>
                            <small class="text-muted d-block text-truncate" x-text="customer ? customer.sub : 'Tap to select a registered customer'"></small>
                        </div>
                        <button type="button" class="btn btn-sm btn-light" x-show="customer && !exchange?.customer" x-on:click.stop="walkIn()" title="Walk-in"><i class="ri-close-line"></i></button>
                        <i class="ri-arrow-down-s-line text-muted" x-show="!customer"></i>
                    </div>
                    <div class="dropdown-menu shadow w-100 p-2" :class="{ show: customerOpen }" x-show="customerOpen" x-cloak style="z-index: 1050">
                        <input x-ref="customerSearch" type="search" class="form-control form-control-sm mb-2" placeholder="Name or phone…" x-model="customerQuery" x-on:input.debounce.120ms="searchCustomers()">
                        <div style="max-height: 240px; overflow-y: auto">
                            <button type="button" class="dropdown-item rounded py-2" x-on:click="walkIn(); customerOpen = false"><i class="ri-walk-line me-2"></i>Walk-in Customer</button>
                            <template x-for="c in customerResults" :key="c.id">
                                <button type="button" class="dropdown-item rounded py-2" x-on:click="chooseCustomer(c)">
                                    <div class="text-start"><div class="fw-medium" x-text="c.label"></div><small class="text-muted d-block" x-text="c.sub"></small></div>
                                </button>
                            </template>
                            <div class="small text-muted px-2 py-1" x-show="!customerResults.length">No customer found. Add them below.</div>
                        </div>
                        <button type="button" class="btn btn-sm btn-light-primary w-100 mt-2" x-on:click="newCustomer.open = true; customerOpen = false; newCustomer.name = customerQuery"><i class="ri-user-add-line me-1"></i>New customer</button>
                    </div>
                </div>
            </div>

            <div class="pos-cart-items">
                <template x-for="set in dealSets" :key="set.key">
                    <div class="cart-line cart-deal">
                        <span class="deal-icon"><i class="ri-gift-line"></i></span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex gap-2">
                                <div class="fw-semibold text-truncate flex-grow-1" x-text="set.name"></div>
                                <button type="button" class="btn btn-sm p-0 text-danger" x-on:click="removeSet(set)" title="Remove deal"><i class="ri-delete-bin-6-line"></i></button>
                            </div>
                            <ul class="deal-pieces">
                                <template x-for="(pc, i) in set.pieces" :key="i">
                                    <li>
                                        <span class="color-dot" :style="'background:' + (pc.hex || '#e5e7eb')"></span>
                                        <span class="text-truncate" x-text="pc.name + ' · ' + pc.variant"></span>
                                        <span class="ms-auto text-success fw-semibold" x-show="freeIndexes(set).includes(i)">Free</span>
                                    </li>
                                </template>
                            </ul>
                            <div class="d-flex align-items-center gap-2 mt-2 flex-wrap">
                                <div class="qty-stepper" title="Number of sets">
                                    <button type="button" x-on:click="decSet(set)"><i class="ri-subtract-line"></i></button>
                                    <input type="number" min="1" :value="set.qty" x-on:change="changeSetQty(set, parseInt($event.target.value, 10) || 0)">
                                    <button type="button" x-on:click="incSet(set)"><i class="ri-add-line"></i></button>
                                </div>
                                <span class="small text-muted" x-show="setNormal(set) > setTotal(set)"><s x-text="money(setNormal(set) * set.qty)"></s></span>
                                <div class="ms-auto fw-semibold tabular-nums text-success" x-text="money(setTotal(set) * set.qty)"></div>
                            </div>
                        </div>
                    </div>
                </template>

                <template x-for="line in cart" :key="line.id">
                    <div class="cart-line" :class="{ 'bg-primary-subtle rounded-3': lastAdded === line.id }" style="transition: background .4s">
                        <span class="color-dot mt-1" :style="'background:' + (line.hex || '#e5e7eb')"></span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex gap-2">
                                <div class="fw-semibold text-truncate flex-grow-1" x-text="line.name"></div>
                                <button type="button" class="btn btn-sm p-0 text-danger" x-on:click="remove(line)" title="Remove"><i class="ri-delete-bin-6-line"></i></button>
                            </div>
                            <small class="text-muted d-block" x-text="line.variant + ' · ' + line.sku"></small>
                            <template x-if="autoTag(line)">
                                <span class="badge bg-success-subtle text-success mt-1"><i class="ri-price-tag-3-line me-1"></i><span x-text="autoTag(line).name + ' · -' + money(autoTag(line).discount)"></span></span>
                            </template>
                            <div class="d-flex align-items-center gap-2 mt-2 flex-wrap">
                                <div class="qty-stepper">
                                    <button type="button" x-on:click="dec(line)"><i class="ri-subtract-line"></i></button>
                                    <input type="number" min="1" :value="line.qty" x-on:change="setQty(line, $event.target.value)">
                                    <button type="button" x-on:click="inc(line)"><i class="ri-add-line"></i></button>
                                </div>
                                <span class="text-muted small">×</span>
                                <template x-if="config.canEditPrice">
                                    <input type="number" step="0.01" min="0" class="form-control form-control-sm" style="width: 92px" x-model.number="line.price" x-on:change="persist()" title="Unit price">
                                </template>
                                <template x-if="!config.canEditPrice"><span class="small" x-text="money(line.price)"></span></template>
                                <div class="ms-auto fw-semibold tabular-nums" x-text="money(lineTotal(line))"></div>
                            </div>
                            <div class="d-flex align-items-center gap-2 mt-1" x-data="{ edit: false }">
                                <button type="button" class="btn btn-link btn-sm p-0 small text-decoration-none" x-show="!edit && !Number(line.discount)" x-on:click="edit = true"><i class="ri-price-tag-3-line"></i> Discount</button>
                                <div class="input-group input-group-sm" style="width: 150px" x-show="edit || Number(line.discount)">
                                    <span class="input-group-text">Disc.</span>
                                    <input type="number" step="0.01" min="0" class="form-control" x-model.number="line.discount" x-on:change="persist()">
                                </div>
                            </div>
                        </div>
                    </div>
                </template>

                <div x-show="!hasItems" class="text-center text-muted py-5">
                    <i class="ri-shopping-basket-2-line" style="font-size: 3rem; opacity: .35"></i>
                    <div class="fw-medium mt-2">Cart is empty</div>
                    <small>Scan a barcode, tap a product or a deal</small>
                </div>
            </div>

            <div class="pos-cart-foot">
                <div class="pos-totals">
                    <div class="row-line"><span class="text-muted">Subtotal</span><span class="tabular-nums" x-text="money(subtotal)"></span></div>
                    <template x-for="d in appliedDeals" :key="'ad' + d.deal_id">
                        <div class="row-line text-success"><span class="text-truncate"><i class="ri-price-tag-3-line me-1"></i><span x-text="d.name + (d.times > 1 ? ' ×' + d.times : '')"></span></span><span class="tabular-nums" x-text="'-' + money(d.saving)"></span></div>
                    </template>
                    <div class="row-line align-items-center">
                        <span class="text-muted d-flex align-items-center gap-2">Discount
                            <span class="input-group input-group-sm" style="width: 130px">
                                <input type="number" min="0" step="0.01" class="form-control" x-model.number="discountValue" x-on:change="persist()">
                                <button type="button" class="btn btn-light border" x-on:click="discountType = discountType === 'amount' ? 'percent' : 'amount'; persist()" x-text="discountType === 'amount' ? config.currency : '%'"></button>
                            </span>
                        </span>
                        <span class="tabular-nums text-danger" x-text="'-' + money(discountAmount)"></span>
                    </div>
                    <template x-if="config.taxRate > 0">
                        <div class="row-line">
                            <label class="text-muted d-flex align-items-center gap-2 mb-0"><input type="checkbox" class="form-check-input mt-0" x-model="applyTax"> Tax (<span x-text="config.taxRate"></span>%)</label>
                            <span class="tabular-nums" x-text="money(taxAmount)"></span>
                        </div>
                    </template>
                    <template x-if="exchangeCredit > 0">
                        <div class="row-line text-info"><span>Exchange credit</span><span class="tabular-nums" x-text="'-' + money(exchangeCredit)"></span></div>
                    </template>
                    <div class="row-line grand"><span>Total</span><span class="tabular-nums" x-text="money(payable)"></span></div>
                </div>
                <div class="d-flex gap-2 mt-3">
                    <button type="button" class="btn btn-light-warning px-3" x-on:click="hold()" :disabled="!hasItems" title="Hold cart"><i class="ri-pause-line"></i></button>
                    <button type="button" class="btn btn-light-danger px-3" x-on:click="clearCart()" :disabled="!hasItems" title="Clear cart"><i class="ri-delete-bin-line"></i></button>
                    <button type="button" class="btn btn-primary pos-pay-btn flex-grow-1" x-on:click="openCheckout()" :disabled="!hasItems">
                        <i class="ri-secure-payment-line me-1"></i>Pay <span x-text="money(payable)"></span>
                    </button>
                </div>
            </div>
        </aside>
    </div>

    {{-- Mobile bottom bar --}}
    <div class="pos-mobile-bar" x-on:click="cartOpen = true" x-show="!cartOpen" x-cloak>
        <i class="ri-shopping-cart-2-fill fs-4"></i>
        <div class="flex-grow-1 lh-sm">
            <div class="fw-semibold" x-text="itemCount + ' item' + (itemCount === 1 ? '' : 's')"></div>
            <small class="opacity-75" x-text="customer ? customer.label : 'Walk-in'"></small>
        </div>
        <span class="fw-bold fs-5 tabular-nums" x-text="money(payable)"></span>
        <button type="button" class="btn btn-light btn-sm fw-semibold" x-on:click.stop="openCheckout()" :disabled="!hasItems">Pay</button>
    </div>

    {{-- ================= Variant picker (colour x size matrix) ================= --}}
    <div class="sgms-modal" x-show="picker" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="picker = null"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="picker = null">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content" x-show="picker" x-transition>
                    <div class="modal-header position-relative">
                        <div>
                            <h5 class="modal-title fw-semibold" x-text="picker?.n"></h5>
                            <small class="text-muted">Tap a size to add it to the cart</small>
                        </div>
                        <button type="button" class="btn-close" x-on:click="picker = null"></button>
                    </div>
                    <div class="modal-body variant-matrix">
                        <table class="table table-borderless mb-0">
                            <thead>
                                <tr>
                                    <th class="text-start text-muted small">Colour</th>
                                    <template x-for="sz in pickerSizes" :key="'h' + sz"><th class="small" x-text="sz ? sizeCode(sz) : 'One size'"></th></template>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="co in pickerColors" :key="'r' + co">
                                    <tr>
                                        <td class="text-start text-nowrap"><span class="color-dot me-1" :style="'background:' + (colorHex(co) || '#e5e7eb')"></span><span class="small fw-medium" x-text="co ? colorName(co) : 'Standard'"></span></td>
                                        <template x-for="sz in pickerSizes" :key="'c' + co + '-' + sz">
                                            <td>
                                                <template x-if="pickerCell(co, sz)">
                                                    <button type="button" class="variant-cell" :disabled="strictStock && pickerCell(co, sz).q <= 0" x-on:click="addVariant(pickerCell(co, sz).id)">
                                                        <span class="fw-semibold" x-text="money(pickerCell(co, sz).p).replace('.00', '')"></span>
                                                        <small x-text="pickerCell(co, sz).q > 0 ? pickerCell(co, sz).q + ' in stock' : 'Sold out'"></small>
                                                    </button>
                                                </template>
                                                <template x-if="!pickerCell(co, sz)"><span class="text-muted">—</span></template>
                                            </td>
                                        </template>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-primary" x-on:click="picker = null">Done</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ================= Checkout ================= --}}
    <div class="sgms-modal" x-show="checkoutOpen" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="if (!submitting && !result) checkoutOpen = false"></div>
        <div class="modal modal-sheet show" style="display:block">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    {{-- Success --}}
                    <template x-if="result">
                        <div class="modal-body text-center py-5">
                            <span class="success-check mb-3"><i class="ri-check-line"></i></span>
                            <h4 class="fw-semibold mb-1">Sale completed</h4>
                            <p class="text-muted mb-2"><span x-text="result.sale.invoice"></span> · <span x-text="result.sale.customer"></span></p>
                            <p class="small text-warning mb-3" x-show="!result.live"><i class="ri-wifi-off-line me-1"></i>Saved on this till. It is sent to the server when the internet is back.</p>
                            <div class="d-inline-flex flex-column gap-1 text-start border rounded-3 p-3 mb-4" style="min-width: 260px">
                                <div class="d-flex justify-content-between gap-4"><span class="text-muted">Total</span><b x-text="money(result.sale.total)"></b></div>
                                <div class="d-flex justify-content-between gap-4"><span class="text-muted">Paid</span><span x-text="money(result.sale.paid)"></span></div>
                                <div class="d-flex justify-content-between gap-4 text-warning" x-show="result.sale.due > 0"><span>On account</span><b x-text="money(result.sale.due)"></b></div>
                                <div class="d-flex justify-content-between gap-4 fs-4 text-success" x-show="result.change > 0"><span>Change</span><b x-text="money(result.change)"></b></div>
                            </div>
                            <div class="d-flex flex-wrap justify-content-center gap-2">
                                <button type="button" class="btn btn-light-primary" x-on:click="printResult()"><i class="ri-printer-line me-1"></i>Print receipt</button>
                                <a :href="result.view_url" class="btn btn-light" x-show="result.live"><i class="ri-file-text-line me-1"></i>View invoice</a>
                                <button type="button" class="btn btn-primary px-4" x-on:click="newSale()" x-init="$el.focus()"><i class="ri-add-line me-1"></i>New sale</button>
                            </div>
                        </div>
                    </template>

                    {{-- Payment --}}
                    <template x-if="!result">
                        <div class="d-flex flex-column" style="min-height: 0">
                            <div class="modal-header position-relative">
                                <div>
                                    <h5 class="modal-title fw-semibold">Checkout</h5>
                                    <small class="text-muted" x-text="(customer ? customer.label : 'Walk-in Customer') + ' · ' + itemCount + ' items'"></small>
                                </div>
                                <button type="button" class="btn-close" x-on:click="checkoutOpen = false" :disabled="submitting"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3">
                                    <div class="col-md-5">
                                        <div class="bg-primary-subtle rounded-3 p-3 text-center mb-3">
                                            <div class="text-muted small">Amount payable</div>
                                            <div class="fs-2 fw-bold text-primary tabular-nums" x-text="money(payable)"></div>
                                            <div class="small text-info" x-show="exchangeCredit > 0" x-text="'after ' + money(exchangeCredit) + ' exchange credit'"></div>
                                        </div>
                                        <template x-if="customer && customer.balance > 0">
                                            <div class="alert alert-warning py-2 small mb-3"><i class="ri-error-warning-line me-1"></i>Existing balance due: <b x-text="money(customer.balance)"></b></div>
                                        </template>
                                        <div class="small text-muted mb-2">Quick pay in full</div>
                                        <div class="d-grid gap-2">
                                            <template x-for="a in config.accounts" :key="'q' + a.id">
                                                <button type="button" class="btn btn-light text-start d-flex align-items-center gap-2" x-on:click="payFullWith(a.id)">
                                                    <i :class="a.icon"></i><span class="flex-grow-1 text-truncate" x-text="a.name"></span><i class="ri-arrow-right-s-line"></i>
                                                </button>
                                            </template>
                                            <button type="button" class="btn btn-light-warning text-start d-flex align-items-center gap-2" x-on:click="putOnAccount()" :disabled="!customer">
                                                <i class="ri-book-open-line"></i><span class="flex-grow-1">Add to customer account (credit)</span>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="col-md-7">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <h6 class="mb-0">Payments</h6>
                                            <button type="button" class="btn btn-sm btn-light-primary" x-on:click="addPayment()"><i class="ri-add-line me-1"></i>Split</button>
                                        </div>
                                        <div class="vstack gap-2">
                                            <template x-for="(p, i) in payments" :key="i">
                                                <div class="pay-row">
                                                    <div class="d-flex gap-2">
                                                        <select class="form-select form-select-sm" x-model.number="p.account">
                                                            <template x-for="a in config.accounts" :key="'o' + a.id"><option :value="a.id" x-text="a.name" :selected="a.id === Number(p.account)"></option></template>
                                                        </select>
                                                        <input type="number" min="0" step="0.01" class="form-control form-control-sm text-end fw-semibold" style="max-width: 130px" x-model.number="p.amount">
                                                        <button type="button" class="btn btn-sm btn-light-danger" x-on:click="removePayment(i)"><i class="ri-close-line"></i></button>
                                                    </div>
                                                    <input type="text" class="form-control form-control-sm mt-2" placeholder="Reference / transaction ID (optional)" x-model="p.ref" x-show="!isCash(p.account)">
                                                </div>
                                            </template>
                                            <div class="text-muted small text-center py-2 border rounded-3" x-show="!payments.length">No payment — full amount goes to the customer's account.</div>
                                        </div>

                                        <div class="mt-3" x-show="cashPayment">
                                            <label class="form-label small mb-1">Cash tendered</label>
                                            <div class="quick-cash mb-2">
                                                <template x-for="v in quickCashOptions" :key="'c' + v">
                                                    <button type="button" class="btn btn-sm btn-light" x-on:click="setTendered(v)" x-text="money(v).replace('.00', '')"></button>
                                                </template>
                                            </div>
                                            <input type="number" min="0" step="1" class="form-control" placeholder="Amount received" x-model.number="tendered">
                                            <div class="d-flex justify-content-between mt-2 fs-5" x-show="change > 0"><span>Change to return</span><b class="text-success tabular-nums" x-text="money(change)"></b></div>
                                        </div>

                                        <div class="border-top mt-3 pt-3">
                                            <div class="d-flex justify-content-between"><span class="text-muted">Paying now</span><b class="tabular-nums" x-text="money(paidTotal)"></b></div>
                                            <div class="d-flex justify-content-between" :class="remaining > 0 ? 'text-warning' : 'text-success'" x-show="Math.abs(remaining) > 0.009">
                                                <span x-text="remaining > 0 ? 'To customer account (credit)' : 'Over payment'"></span>
                                                <b class="tabular-nums" x-text="money(Math.abs(remaining))"></b>
                                            </div>
                                        </div>
                                        <input type="text" class="form-control form-control-sm mt-3" placeholder="Note on invoice (optional)" x-model="notes">
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer flex-column align-items-stretch">
                                <div class="alert alert-danger py-2 small mb-2" x-show="checkoutError" x-text="checkoutError"></div>
                                <button type="button" class="btn btn-success btn-lg w-100" x-on:click="submit()" :disabled="submitting || !!checkoutError">
                                    <span x-show="!submitting"><i class="ri-check-double-line me-1"></i>Complete sale · <span x-text="money(payable)"></span></span>
                                    <span x-show="submitting"><span class="spinner-border spinner-border-sm me-2"></span>Processing…</span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>

    {{-- ================= Deal builder: one step per piece ================= --}}
    <div class="sgms-modal" x-show="dealPick" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="closeDeal()"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="closeDeal()">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <template x-if="dealPick">
                    <div class="modal-content">
                        <div class="modal-header position-relative">
                            <div class="min-w-0">
                                <h5 class="modal-title fw-semibold text-truncate"><i class="ri-gift-line text-success me-1"></i><span x-text="dealPick.deal.name"></span></h5>
                                <small class="text-muted">
                                    <span x-text="dealPick.deal.offer"></span> ·
                                    <span x-text="dealPick.phase === 'summary' ? 'Check and add' : 'Piece ' + (dealPick.step + 1) + ' of ' + dealPick.deal.steps.length"></span>
                                </small>
                            </div>
                            <button type="button" class="btn-close" x-on:click="closeDeal()"></button>
                        </div>
                        <div class="deal-steps" aria-hidden="true">
                            <template x-for="(st, i) in dealPick.deal.steps" :key="'ds' + i">
                                <span :class="{ done: i < dealPick.step, now: i === dealPick.step && dealPick.phase !== 'summary' }"></span>
                            </template>
                        </div>
                        <div class="modal-body">
                            {{-- Picked so far --}}
                            <div class="d-flex flex-wrap gap-1 mb-3" x-show="dealPick.picks.length && dealPick.phase !== 'summary'">
                                <template x-for="(id, i) in dealPick.picks" :key="'pk' + i">
                                    <span class="badge bg-light text-body border d-inline-flex align-items-center gap-1">
                                        <span class="color-dot" :style="'background:' + (pieceOf(id).hex || '#e5e7eb')"></span>
                                        <span x-text="pieceOf(id).name + ' · ' + pieceOf(id).variant"></span>
                                    </span>
                                </template>
                            </div>

                            <template x-if="dealPick.phase !== 'summary'">
                                <div>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                        <div class="pos-search flex-grow-1" style="min-width: 220px">
                                            <i class="ri-barcode-box-line"></i>
                                            <input x-ref="dealScan" type="search" class="form-control" placeholder="Scan a tag for this piece…" autocomplete="off"
                                                   x-model="dealPick.scan" x-on:keydown.enter.prevent="scanDealPiece()">
                                        </div>
                                        <button type="button" class="btn btn-light-primary" x-show="sameAsLast" x-on:click="pickDealVariant(sameAsLast)">
                                            <i class="ri-file-copy-line me-1"></i>Same as last piece
                                        </button>
                                    </div>
                                    <div class="small text-muted mb-2">Pick 1 of: <b class="text-body" x-text="dealPick.deal.steps[dealPick.step].hint"></b></div>
                                </div>
                            </template>

                            {{-- Step: which product --}}
                            <template x-if="dealPick.phase === 'product'">
                                <div class="deal-products">
                                    <template x-for="p in stepProducts(dealPick.deal, dealPick.step)" :key="'dp' + p.id">
                                        <button type="button" class="pos-product" :class="{ 'is-out': productRemaining(p) <= 0 }" :disabled="strictStock && productRemaining(p) <= 0" x-on:click="pickDealProduct(p)">
                                            <div class="pos-thumb">
                                                <template x-if="p.img"><img :src="p.img" :alt="p.n" loading="lazy"></template>
                                                <template x-if="!p.img"><span class="initials" x-text="initials(p.n)"></span></template>
                                                <span class="badge stock-badge" :class="productRemaining(p) > 0 ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'" x-text="productRemaining(p) > 0 ? productRemaining(p) + ' pcs' : 'Out'"></span>
                                            </div>
                                            <div class="info">
                                                <div class="name text-truncate-2" x-text="p.n"></div>
                                                <span class="price text-nowrap" x-text="priceLabel(p)"></span>
                                            </div>
                                        </button>
                                    </template>
                                </div>
                            </template>

                            {{-- Step: colour x size of the chosen product --}}
                            <template x-if="dealPick.phase === 'variant'">
                                <div>
                                    <div class="fw-semibold mb-2" x-text="dealPick.product.n"></div>
                                    <div class="variant-matrix">
                                        <table class="table table-borderless mb-0">
                                            <thead>
                                                <tr>
                                                    <th class="text-start text-muted small">Colour</th>
                                                    <template x-for="sz in dealPickSizes" :key="'dh' + sz"><th class="small" x-text="sz ? sizeCode(sz) : 'One size'"></th></template>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <template x-for="co in dealPickColors" :key="'dr' + co">
                                                    <tr>
                                                        <td class="text-start text-nowrap"><span class="color-dot me-1" :style="'background:' + (colorHex(co) || '#e5e7eb')"></span><span class="small fw-medium" x-text="co ? colorName(co) : 'Standard'"></span></td>
                                                        <template x-for="sz in dealPickSizes" :key="'dc' + co + '-' + sz">
                                                            <td>
                                                                <template x-if="dealCell(co, sz)">
                                                                    <button type="button" class="variant-cell" :disabled="!pickable(dealCell(co, sz).id)" x-on:click="pickDealVariant(dealCell(co, sz).id)">
                                                                        <span class="fw-semibold" x-text="money(dealCell(co, sz).p).replace('.00', '')"></span>
                                                                        <small x-text="pickRemaining(dealCell(co, sz).id) > 0 ? pickRemaining(dealCell(co, sz).id) + ' left' : 'Sold out'"></small>
                                                                    </button>
                                                                </template>
                                                                <template x-if="!dealCell(co, sz)"><span class="text-muted">—</span></template>
                                                            </td>
                                                        </template>
                                                    </tr>
                                                </template>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </template>

                            {{-- Summary --}}
                            <template x-if="dealPick.phase === 'summary' && dealDraft">
                                <div>
                                    <ul class="list-group mb-3">
                                        <template x-for="(pc, i) in dealDraft.pieces" :key="'sm' + i">
                                            <li class="list-group-item d-flex align-items-center gap-2">
                                                <span class="color-dot" :style="'background:' + (pc.hex || '#e5e7eb')"></span>
                                                <div class="min-w-0 flex-grow-1"><div class="fw-medium text-truncate" x-text="pc.name"></div><small class="text-muted" x-text="pc.variant + ' · ' + pc.sku"></small></div>
                                                <span class="badge bg-success" x-show="freeIndexes(dealDraft).includes(i)">Free</span>
                                                <span class="tabular-nums" :class="{ 'text-decoration-line-through text-muted': freeIndexes(dealDraft).includes(i) }" x-text="money(pc.price)"></span>
                                            </li>
                                        </template>
                                    </ul>
                                    <div class="d-flex justify-content-between text-muted"><span>Normal price</span><s class="tabular-nums" x-text="money(setNormal(dealDraft))"></s></div>
                                    <div class="d-flex justify-content-between fs-5 fw-bold"><span>Deal price</span><span class="tabular-nums text-success" x-text="money(setTotal(dealDraft))"></span></div>
                                    <div class="text-success small text-end" x-show="setNormal(dealDraft) > setTotal(dealDraft)" x-text="'Customer saves ' + money(setNormal(dealDraft) - setTotal(dealDraft))"></div>
                                </div>
                            </template>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light me-auto" x-on:click="dealBack()"><i class="ri-arrow-left-line me-1"></i><span x-text="dealPick.step === 0 && dealPick.phase !== 'variant' ? 'Cancel' : 'Back'"></span></button>
                            <button type="button" class="btn btn-success" x-show="dealPick.phase === 'summary'" x-on:click="addDealSet()"><i class="ri-shopping-cart-2-line me-1"></i>Add to cart</button>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>

    {{-- ================= Held carts ================= --}}
    <div class="sgms-modal" x-show="heldOpen" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="heldOpen = false"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="heldOpen = false">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header position-relative"><h5 class="modal-title fw-semibold">Held carts</h5><button type="button" class="btn-close" x-on:click="heldOpen = false"></button></div>
                    <div class="modal-body">
                        <template x-for="(h, i) in held" :key="h.at">
                            <div class="d-flex align-items-center gap-3 border rounded-3 p-2 mb-2">
                                <div class="flex-grow-1">
                                    <div class="fw-semibold" x-text="h.label"></div>
                                    <small class="text-muted" x-text="h.items + ' items · ' + timeAgo(h.at)"></small>
                                </div>
                                <b class="tabular-nums" x-text="money(h.total)"></b>
                                <button type="button" class="btn btn-sm btn-primary" x-on:click="recall(i)">Recall</button>
                                <button type="button" class="btn btn-sm btn-light-danger" x-on:click="dropHeld(i)"><i class="ri-delete-bin-line"></i></button>
                            </div>
                        </template>
                        <div x-show="!held.length"><x-empty-state icon="ri-pause-circle-line" title="No held carts" text="Use the pause button in the cart to park a sale." /></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ================= Return / refund / exchange ================= --}}
    <div class="sgms-modal" x-show="ret" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="closeReturn()"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="closeReturn()">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <template x-if="ret">
                    <div class="modal-content">
                        <div class="modal-header position-relative">
                            <div>
                                <h5 class="modal-title fw-semibold"><i class="ri-arrow-go-back-line text-info me-1"></i>Return / exchange</h5>
                                <small class="text-muted" x-text="ret.phase === 'find' ? 'Scan the receipt or type the invoice number' : (ret.phase === 'done' ? 'Done' : ret.sale.n + ' · ' + (ret.sale.cn || 'Walk-in Customer'))"></small>
                            </div>
                            <button type="button" class="btn-close" x-on:click="closeReturn()" :disabled="ret.saving"></button>
                        </div>

                        {{-- Find the invoice --}}
                        <template x-if="ret.phase === 'find'">
                            <div class="modal-body">
                                <form class="d-flex gap-2 mb-2" x-on:submit.prevent="findSale()">
                                    <div class="pos-search flex-grow-1">
                                        <i class="ri-barcode-box-line"></i>
                                        <input x-ref="retSearch" type="search" class="form-control" x-model="ret.query" placeholder="MAIN-T1-00042, INV-000123 or 123" autocomplete="off">
                                    </div>
                                    <button type="submit" class="btn btn-primary" :disabled="ret.finding"><span x-show="!ret.finding">Find</span><span x-show="ret.finding" class="spinner-border spinner-border-sm"></span></button>
                                </form>
                                <div class="text-danger small mb-2" x-show="ret.error" x-text="ret.error"></div>
                                <div class="small text-muted mb-2">Recent sales on this till's branch</div>
                                <div class="list-group">
                                    <template x-for="s in recentSales" :key="(s.id || s.ref) + s.n">
                                        <button type="button" class="list-group-item list-group-item-action d-flex align-items-center gap-2" x-on:click="pickSale(s)">
                                            <div class="min-w-0 flex-grow-1">
                                                <div class="fw-semibold"><span x-text="s.n"></span> <span class="badge bg-warning-subtle text-warning ms-1" x-show="s.local">On this till</span></div>
                                                <small class="text-muted" x-text="(s.cn || 'Walk-in') + ' · ' + new Date(s.at).toLocaleString()"></small>
                                            </div>
                                            <b class="tabular-nums" x-text="money(s.total)"></b>
                                        </button>
                                    </template>
                                </div>
                                <div class="text-muted small text-center py-3" x-show="!recentSales.length">No sales on this till yet.</div>
                            </div>
                        </template>

                        {{-- Pick items and how the money goes back --}}
                        <template x-if="ret.phase === 'items' && retSale">
                            <div class="modal-body">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="small text-muted">Items coming back</span>
                                    <button type="button" class="btn btn-sm btn-light" x-on:click="returnAll()">Return all</button>
                                </div>
                                <div class="vstack gap-2 mb-3">
                                    <template x-for="(item, i) in retSale.items" :key="'ri' + i">
                                        <div class="border rounded-3 p-2 d-flex align-items-center gap-2" :class="{ 'opacity-50': returnable(i) <= 0 }">
                                            <div class="min-w-0 flex-grow-1">
                                                <div class="fw-medium text-truncate" x-text="item.name"></div>
                                                <small class="text-muted d-block">
                                                    <span x-text="item.var"></span> · <span x-text="item.q + ' sold'"></span><span x-show="item.rq" x-text="', ' + item.rq + ' returned'"></span>
                                                    · <span x-text="money(item.q ? item.tp / item.q : 0) + ' each'"></span>
                                                </small>
                                                <span class="badge bg-success-subtle text-success mt-1" x-show="item.g"><i class="ri-gift-line me-1"></i><span x-text="item.dn + ': returns as a whole set'"></span></span>
                                            </div>
                                            <div class="qty-stepper" x-show="returnable(i) > 0">
                                                <button type="button" x-on:click="setRetQty(i, (ret.qty[i] || 0) - 1)"><i class="ri-subtract-line"></i></button>
                                                <input type="number" min="0" :max="returnable(i)" :value="ret.qty[i] || 0" x-on:change="setRetQty(i, $event.target.value)">
                                                <button type="button" x-on:click="setRetQty(i, (ret.qty[i] || 0) + 1)"><i class="ri-add-line"></i></button>
                                            </div>
                                            <span class="small text-muted" x-show="returnable(i) <= 0">All returned</span>
                                        </div>
                                    </template>
                                </div>

                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label small mb-1">Money back</label>
                                        <select class="form-select" x-model="ret.pay">
                                            <template x-for="a in config.accounts" :key="'ra' + a.id"><option :value="'account:' + a.id" x-text="'Refund from ' + a.name"></option></template>
                                            <option value="ledger" :disabled="!saleCustomer(ret.sale)">Credit the customer's account</option>
                                            <option value="exchange">Exchange: use it on new items</option>
                                        </select>
                                        <div class="form-check mt-2">
                                            <input class="form-check-input" type="checkbox" id="ret-restock" x-model="ret.restock">
                                            <label class="form-check-label small" for="ret-restock">Put the items back in stock</label>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label small mb-1">Reason (optional)</label>
                                        <input type="text" class="form-control" x-model="ret.reason" placeholder="Wrong size, faulty…" maxlength="255">
                                    </div>
                                </div>

                                <div class="border-top mt-3 pt-3">
                                    <div class="d-flex justify-content-between"><span class="text-muted">Value of the items</span><b class="tabular-nums" x-text="money(retValue.total)"></b></div>
                                    <div class="d-flex justify-content-between text-warning" x-show="retValue.adjusted > 0"><span>Clears the unpaid balance of this bill</span><span class="tabular-nums" x-text="'-' + money(retValue.adjusted)"></span></div>
                                    <div class="d-flex justify-content-between fs-5 fw-bold mt-1">
                                        <span x-text="ret.pay === 'exchange' ? 'Exchange credit' : (ret.pay === 'ledger' ? 'To the account' : 'Refund')"></span>
                                        <span class="tabular-nums text-success" x-text="money(retValue.remaining)"></span>
                                    </div>
                                </div>
                            </div>
                        </template>

                        {{-- Done --}}
                        <template x-if="ret.phase === 'done' && ret.done">
                            <div class="modal-body text-center py-4">
                                <span class="success-check mb-3"><i class="ri-check-line"></i></span>
                                <h5 class="fw-semibold mb-1">Return <span x-text="ret.done.number"></span> saved</h5>
                                <p class="text-muted mb-1" x-show="ret.done.refunded > 0">Give back <b class="text-body" x-text="money(ret.done.refunded)"></b></p>
                                <p class="text-muted mb-1" x-show="ret.done.method === 'ledger'">Credited to the customer's account</p>
                                <p class="small text-warning" x-show="!ret.done.live"><i class="ri-wifi-off-line me-1"></i>Saved on this till. It is sent to the server when the internet is back.</p>
                            </div>
                        </template>

                        <div class="modal-footer">
                            <template x-if="ret.phase === 'items'">
                                <div class="d-flex w-100 gap-2">
                                    <button type="button" class="btn btn-light me-auto" x-on:click="ret.phase = 'find'; ret.sale = null"><i class="ri-arrow-left-line me-1"></i>Back</button>
                                    <button type="button" class="btn btn-success" x-on:click="saveReturn()" :disabled="ret.saving || !retCount">
                                        <span x-show="!ret.saving"><i class="ri-check-double-line me-1"></i><span x-text="ret.pay === 'exchange' ? 'Return and pick new items' : 'Complete return'"></span></span>
                                        <span x-show="ret.saving"><span class="spinner-border spinner-border-sm me-2"></span>Saving…</span>
                                    </button>
                                </div>
                            </template>
                            <template x-if="ret.phase === 'done'">
                                <div class="d-flex w-100 gap-2 justify-content-end">
                                    <button type="button" class="btn btn-light-primary" x-on:click="printReturn()"><i class="ri-printer-line me-1"></i>Print slip</button>
                                    <button type="button" class="btn btn-primary" x-on:click="closeReturn()">Done</button>
                                </div>
                            </template>
                            <template x-if="ret.phase === 'find'">
                                <button type="button" class="btn btn-light" x-on:click="closeReturn()">Close</button>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>

    {{-- ================= Till & sync ================= --}}
    <div class="sgms-modal" x-show="syncOpen" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="syncOpen = false"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="syncOpen = false">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header position-relative">
                        <div>
                            <h5 class="modal-title fw-semibold">Till &amp; sync</h5>
                            <small class="text-muted"><span x-text="till ? till.label + ' · ' + till.prefix : 'Not set up yet'"></span> · {{ $branch->name }}</small>
                        </div>
                        <button type="button" class="btn-close" x-on:click="syncOpen = false"></button>
                    </div>
                    <div class="modal-body">
                        <div class="d-flex align-items-center gap-2 mb-3">
                            <span class="pos-net" :class="netClass"><i :class="online && !signedOut ? 'ri-wifi-line' : 'ri-wifi-off-line'"></i><span x-text="netLabel"></span></span>
                            <span class="small text-muted ms-auto text-end">
                                Products and stock: <span x-text="ago(dataAt)"></span><br>
                                Last sync: <span x-text="ago(lastSync)"></span>
                            </span>
                        </div>

                        <div class="alert alert-warning small py-2 d-flex gap-2" x-show="!canReopen">
                            <i class="ri-error-warning-line"></i>
                            <span>This device can sell through an internet drop, but it can't <b>reopen</b> the POS without internet: the site needs HTTPS for that. Keep the page open while offline. Sales waiting here are kept even if the device is switched off, and are sent once it is back online.</span>
                        </div>

                        <h6 class="mb-2">Waiting to be sent <span class="badge bg-warning-subtle text-warning" x-text="queue.length"></span></h6>
                        <div class="list-group mb-2">
                            <template x-for="e in queue" :key="e.ref">
                                <div class="list-group-item d-flex align-items-start gap-2">
                                    <i class="mt-1" :class="e.status === 'error' ? 'ri-error-warning-line text-danger' : 'ri-time-line text-warning'"></i>
                                    <div class="min-w-0 flex-grow-1">
                                        <div class="fw-medium" x-text="e.label"></div>
                                        <small class="text-muted d-block" x-text="new Date(e.at).toLocaleString()"></small>
                                        <small class="text-danger d-block" x-show="e.error" x-text="e.error"></small>
                                    </div>
                                    <b class="tabular-nums small" x-show="e.total" x-text="money(e.total)"></b>
                                    <button type="button" class="btn btn-sm btn-light-danger" x-show="config.user.manager && e.status === 'error'" x-on:click="dropEntry(e)" title="Delete from this till"><i class="ri-delete-bin-line"></i></button>
                                </div>
                            </template>
                        </div>
                        <div class="text-muted small text-center py-3 border rounded-3" x-show="!queue.length"><i class="ri-checkbox-circle-line text-success me-1"></i>Everything on this till has been sent.</div>
                        <p class="small text-muted mt-3 mb-0">Sales made offline are sent automatically when the internet is back. Anything unusual (stock below zero, changed prices) is marked on the sale for a manager to check.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light me-auto" x-on:click="refresh(true)" :disabled="refreshing"><i class="ri-download-cloud-2-line me-1"></i>Update products</button>
                        <button type="button" class="btn btn-primary" x-on:click="syncNow(true)" :disabled="syncing || !queue.length"><i class="ri-upload-cloud-2-line me-1"></i>Send now</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ================= New customer ================= --}}
    <div class="sgms-modal" x-show="newCustomer.open" x-cloak>
        <div class="sgms-modal-backdrop" x-on:click="newCustomer.open = false"></div>
        <div class="modal modal-sheet show" style="display:block" x-on:mousedown.self="newCustomer.open = false">
            <div class="modal-dialog modal-dialog-centered modal-sm">
                <div class="modal-content">
                    <div class="modal-header position-relative"><h5 class="modal-title fw-semibold">New customer</h5><button type="button" class="btn-close" x-on:click="newCustomer.open = false"></button></div>
                    <form class="modal-body vstack gap-3" x-on:submit.prevent="saveNewCustomer()">
                        <div><label class="form-label">Name</label><input class="form-control" x-model="newCustomer.name" required></div>
                        <div><label class="form-label">Phone</label><input class="form-control" x-model="newCustomer.phone" inputmode="tel" placeholder="03XXXXXXXXX" required></div>
                        <button type="submit" class="btn btn-primary" :disabled="newCustomer.saving"><i class="ri-user-add-line me-1"></i>Save & select</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
