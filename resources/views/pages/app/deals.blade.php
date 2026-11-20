<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Category;
use App\Models\Deal;
use App\Models\Product;
use App\Models\SaleItem;
use App\Support\Catalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Deals')] class extends Component {
    use InteractsWithUi;

    public array $form = [];

    public function mount(): void
    {
        $this->resetForm();
    }

    protected function blankPart(): array
    {
        return ['quantity' => 1, 'product_ids' => [], 'category_ids' => []];
    }

    protected function resetForm(): void
    {
        $this->form = [
            'id' => null, 'name' => '', 'type' => 'bundle', 'channel' => 'both',
            'price' => '', 'buy_qty' => 2, 'get_qty' => 1, 'discount_type' => 'percent', 'discount_value' => '',
            'max_per_bill' => '', 'starts_at' => '', 'expires_at' => '', 'is_active' => true,
            'parts' => [$this->blankPart(), $this->blankPart()],
        ];
    }

    public function create(): void
    {
        $this->resetForm();
        $this->resetValidation();
        $this->openModal('deal');
    }

    public function edit(int $id): void
    {
        $deal = Deal::query()->with('parts')->findOrFail($id);
        $this->form = [
            'id' => $deal->id,
            'name' => $deal->name,
            'type' => $deal->type,
            'channel' => $deal->channel,
            'price' => $deal->price !== null ? (float) $deal->price : '',
            'buy_qty' => $deal->buy_qty ?? 2,
            'get_qty' => $deal->get_qty ?? 1,
            'discount_type' => $deal->discount_type ?? 'percent',
            'discount_value' => $deal->discount_value !== null ? (float) $deal->discount_value : '',
            'max_per_bill' => $deal->max_per_bill ?? '',
            'starts_at' => $deal->starts_at?->toDateString() ?? '',
            'expires_at' => $deal->expires_at?->toDateString() ?? '',
            'is_active' => $deal->is_active,
            'parts' => $deal->parts->map(fn ($p) => [
                'quantity' => $p->quantity,
                'product_ids' => array_map('intval', $p->product_ids ?? []),
                'category_ids' => array_map('intval', $p->category_ids ?? []),
            ])->all() ?: [$this->blankPart()],
        ];

        if ($deal->type === 'bundle' && count($this->form['parts']) < 2) {
            $this->form['parts'][] = $this->blankPart();
        }

        $this->resetValidation();
        $this->openModal('deal');
    }

    public function updatedFormType(string $type): void
    {
        // Bundles start with two slots ("a shirt + a pair of jeans"); the rest use one.
        if ($type === 'bundle' && count($this->form['parts']) < 2) {
            $this->form['parts'][] = $this->blankPart();
        }

        if ($type === 'multibuy' && (int) $this->form['buy_qty'] < 2) {
            $this->form['buy_qty'] = 3;
        }

        $this->resetValidation();
    }

    public function addPart(): void
    {
        if (count($this->form['parts']) < 6) {
            $this->form['parts'][] = $this->blankPart();
        }
    }

    public function removePart(int $index): void
    {
        if (count($this->form['parts']) > 1) {
            unset($this->form['parts'][$index]);
            $this->form['parts'] = array_values($this->form['parts']);
        }
    }

    public function addProduct(int $part, int $productId): void
    {
        if (! isset($this->form['parts'][$part]) || ! Product::query()->whereKey($productId)->exists()) {
            return;
        }

        $ids = $this->form['parts'][$part]['product_ids'];

        if (! in_array($productId, $ids, true)) {
            $this->form['parts'][$part]['product_ids'][] = $productId;
        }
    }

    public function removeProduct(int $part, int $productId): void
    {
        $this->form['parts'][$part]['product_ids'] = array_values(array_diff($this->form['parts'][$part]['product_ids'] ?? [], [$productId]));
    }

    public function toggleCategory(int $part, int $categoryId): void
    {
        $ids = array_map('intval', $this->form['parts'][$part]['category_ids'] ?? []);
        $this->form['parts'][$part]['category_ids'] = in_array($categoryId, $ids, true)
            ? array_values(array_diff($ids, [$categoryId]))
            : [...$ids, $categoryId];
    }

    #[Renderless]
    public function searchProducts(string $term = ''): array
    {
        return Product::query()->active()->with('category:id,name')
            ->when(trim($term) !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.trim($term).'%')->orWhere('sku', 'like', trim($term).'%')))
            ->orderBy('name')->limit(25)->get(['id', 'name', 'sku', 'category_id'])
            ->map(fn ($p) => ['id' => $p->id, 'label' => $p->name, 'sub' => trim(($p->category?->name ?? 'No category').' · '.$p->sku)])
            ->all();
    }

    public function save(): void
    {
        $type = $this->form['type'];
        $parts = $type === 'bundle' ? $this->form['parts'] : [reset($this->form['parts']) ?: $this->blankPart()];

        $this->validate([
            'form.name' => ['required', 'string', 'max:120'],
            'form.type' => ['required', Rule::in(array_keys(Deal::TYPES))],
            'form.channel' => ['required', Rule::in(array_keys(Deal::CHANNELS))],
            'form.price' => [in_array($type, ['bundle', 'multibuy'], true) ? 'required' : 'nullable', 'numeric', 'min:1', 'max:10000000'],
            'form.buy_qty' => [in_array($type, ['bxgy', 'multibuy'], true) ? 'required' : 'nullable', 'integer', $type === 'multibuy' ? 'min:2' : 'min:1', 'max:50'],
            'form.get_qty' => [$type === 'bxgy' ? 'required' : 'nullable', 'integer', 'min:1', 'max:50'],
            'form.discount_type' => [$type === 'discount' ? 'required' : 'nullable', 'in:percent,fixed'],
            'form.discount_value' => [$type === 'discount' ? 'required' : 'nullable', 'numeric', 'min:1', $this->form['discount_type'] === 'percent' ? 'max:90' : 'max:1000000'],
            'form.max_per_bill' => ['nullable', 'integer', 'min:1', 'max:100'],
            'form.starts_at' => ['nullable', 'date'],
            'form.expires_at' => ['nullable', 'date', 'after_or_equal:form.starts_at'],
            'form.parts.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ], [], [
            'form.name' => 'deal name', 'form.price' => 'deal price', 'form.buy_qty' => 'pieces', 'form.get_qty' => 'free pieces',
            'form.discount_value' => 'discount', 'form.expires_at' => 'end date', 'form.parts.*.quantity' => 'pieces',
        ]);

        foreach ($parts as $i => $part) {
            if (! ($part['product_ids'] ?? []) && ! ($part['category_ids'] ?? [])) {
                $this->addError("form.parts.{$i}", $type === 'bundle' ? 'Pick at least one product or category for this slot.' : 'Pick the products or categories this deal covers.');

                return;
            }
        }

        if ($type === 'bundle' && array_sum(array_column($parts, 'quantity')) < 2) {
            $this->addError('form.parts.0', 'A bundle needs at least 2 pieces. Add another slot or raise the pieces.');

            return;
        }

        $user = auth('web')->id();
        $attributes = [
            'name' => trim($this->form['name']),
            'type' => $type,
            'channel' => $this->form['channel'],
            'price' => in_array($type, ['bundle', 'multibuy'], true) ? round_money($this->form['price']) : null,
            'buy_qty' => in_array($type, ['bxgy', 'multibuy'], true) ? (int) $this->form['buy_qty'] : null,
            'get_qty' => $type === 'bxgy' ? (int) $this->form['get_qty'] : null,
            'discount_type' => $type === 'discount' ? $this->form['discount_type'] : null,
            'discount_value' => $type === 'discount' ? round_money($this->form['discount_value']) : null,
            'max_per_bill' => $this->form['max_per_bill'] !== '' && $this->form['max_per_bill'] !== null ? (int) $this->form['max_per_bill'] : null,
            'starts_at' => $this->form['starts_at'] ?: null,
            'expires_at' => $this->form['expires_at'] ?: null,
            'is_active' => (bool) $this->form['is_active'],
            'updated_by' => $user,
        ];

        DB::transaction(function () use ($attributes, $parts, $type, $user) {
            $deal = $this->form['id']
                ? tap(Deal::query()->findOrFail($this->form['id']))->update($attributes)
                : Deal::create($attributes + ['created_by' => $user]);

            $deal->parts()->delete();

            foreach (array_values($parts) as $i => $part) {
                $deal->parts()->create([
                    'quantity' => $type === 'bundle' ? (int) $part['quantity'] : 1,
                    'product_ids' => array_values(array_unique(array_map('intval', $part['product_ids'] ?? []))),
                    'category_ids' => array_values(array_unique(array_map('intval', $part['category_ids'] ?? []))),
                    'sort' => $i,
                ]);
            }
        });

        $this->closeModal('deal');
        $this->toast('Deal saved.');
    }

    public function toggle(int $id): void
    {
        $deal = Deal::query()->findOrFail($id);
        $deal->update(['is_active' => ! $deal->is_active, 'updated_by' => auth('web')->id()]);
    }

    public function delete(int $id): void
    {
        Deal::query()->findOrFail($id)->delete();
        $this->toast('Deal deleted. Past invoices keep their deal prices.');
    }

    public function with(): array
    {
        $deals = Deal::query()->with(['parts', 'updater:id,name', 'creator:id,name'])->latest()->get();
        $productIds = $deals->flatMap(fn ($d) => $d->parts->flatMap(fn ($p) => $p->product_ids ?? []))
            ->merge(collect($this->form['parts'] ?? [])->flatMap(fn ($p) => $p['product_ids'] ?? []))
            ->unique()->values();

        // Times sold and money given away, from the invoices.
        $usage = SaleItem::query()->whereNotNull('deal_id')
            ->groupBy('sale_items.deal_id')
            ->selectRaw('sale_items.deal_id, SUM(sale_items.discount) as given, COUNT(DISTINCT sale_items.sale_id, COALESCE(sale_items.deal_group, sale_items.id)) as times')
            ->get()->keyBy('deal_id');

        return [
            'deals' => $deals,
            'usage' => $usage,
            'productNames' => Product::withTrashed()->whereIn('id', $productIds)->pluck('name', 'id'),
            'categories' => collect(Catalog::categories())->pluck('name', 'id'),
        ];
    }

    /** "Polo Shirt, Henley · Jeans (category)" */
    public function describe(array $part, $productNames, $categories): string
    {
        $names = collect($part['product_ids'] ?? [])->map(fn ($id) => $productNames[(int) $id] ?? null)->filter();
        $cats = collect($part['category_ids'] ?? [])->map(fn ($id) => isset($categories[(int) $id]) ? 'any '.$categories[(int) $id] : null)->filter();

        return $cats->merge($names)->implode(', ') ?: '—';
    }
}; ?>

<div>
    <x-page-header title="Deals" subtitle="Bundles, buy X get Y, multi-buys and price cuts for the POS and the online store.">
        <x-slot:actions>
            <button type="button" class="btn btn-primary" wire:click="create"><i class="ri-add-line me-1"></i>New deal</button>
        </x-slot:actions>
    </x-page-header>

    <div class="alert alert-light border d-flex gap-2 align-items-start small">
        <i class="ri-information-line fs-5 text-primary"></i>
        <div>
            <b>Online</b>, live deals are applied in the shopper's bag automatically (the biggest saving wins).
            <b>At the POS</b>, bundles, buy X get Y and multi-buys are cards in the product grid (and under the <i class="ri-gift-line"></i> Deals chip): the cashier taps one and picks each piece's colour and size; percent / amount off deals apply by themselves.
            Coupons only discount items that are not already in a deal. Items sold in a bundle, buy X get Y or multi-buy can only be returned together.
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 table-stack">
                <thead class="table-light"><tr><th>Deal</th><th>Items</th><th>Where</th><th>Valid</th><th class="text-center">Sold</th><th class="text-end">Given</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    @forelse ($deals as $deal)
                        @php($used = $usage->get($deal->id))
                        <tr wire:key="deal-{{ $deal->id }}">
                            <td data-label="Deal">
                                <div class="fw-semibold">{{ $deal->name }}</div>
                                <span class="badge bg-success-subtle text-success"><i class="ri-price-tag-3-line me-1"></i>{{ $deal->offer }}</span>
                                @if ($deal->max_per_bill)<small class="text-muted ms-1">max {{ $deal->max_per_bill }}/bill</small>@endif
                                <div class="small text-muted mt-1">{{ collect([$deal->updater?->name ? 'Edited by '.$deal->updater->name : ($deal->creator?->name ? 'Added by '.$deal->creator->name : null), $deal->updated_at->diffForHumans()])->filter()->implode(' · ') }}</div>
                            </td>
                            <td data-label="Items" class="small" style="max-width: 280px">
                                @foreach ($deal->parts as $part)
                                    <div>@if ($deal->type === 'bundle')<b>{{ $part->quantity }} ×</b> @endif{{ $this->describe($part->toArray(), $productNames, $categories) }}</div>
                                @endforeach
                            </td>
                            <td data-label="Where" class="small text-nowrap">{{ ['both' => 'Online + POS', 'online' => 'Online', 'pos' => 'POS'][$deal->channel] }}</td>
                            <td data-label="Valid" class="small">{{ $deal->starts_at?->format('d M Y') ?? 'Now' }} to {{ $deal->expires_at?->format('d M Y') ?? 'no end' }}</td>
                            <td data-label="Sold" class="text-md-center">{{ (int) ($used->times ?? 0) }}</td>
                            <td data-label="Given" class="text-end tabular-nums">{{ money($used->given ?? 0) }}</td>
                            <td data-label="Status">
                                @if (! $deal->is_active)
                                    <x-status-badge status="inactive" label="Off" />
                                @elseif (! $deal->isLive())
                                    <span class="badge bg-warning-subtle text-warning">{{ $deal->starts_at?->isFuture() ? 'Scheduled' : 'Ended' }}</span>
                                @else
                                    <x-status-badge status="active" label="Live" />
                                @endif
                            </td>
                            <td class="text-end td-actions text-nowrap">
                                <div class="form-check form-switch d-inline-block align-middle me-2 mb-0" title="On / off">
                                    <input class="form-check-input" type="checkbox" @checked($deal->is_active) wire:click="toggle({{ $deal->id }})" aria-label="Deal on or off">
                                </div>
                                <button type="button" class="btn btn-sm btn-light-primary" wire:click="edit({{ $deal->id }})" title="Edit"><i class="ri-pencil-line"></i></button>
                                <button type="button" class="btn btn-sm btn-light-danger" wire:click="delete({{ $deal->id }})" wire:confirm="Delete the deal &quot;{{ $deal->name }}&quot;? Past invoices keep their deal prices." title="Delete"><i class="ri-delete-bin-line"></i></button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8"><x-empty-state icon="ri-gift-line" title="No deals yet" text="Try a bundle such as Polo + Jeans for Rs. 2,999, or Buy 2 get 1 free on T-shirts." /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <x-modal name="deal" :title="$form['id'] ? 'Edit deal' : 'New deal'" size="lg">
        <form wire:submit="save" id="deal-form" class="row g-3">
            <div class="col-12">
                <label class="form-label">Type of deal</label>
                <div class="row g-2">
                    @foreach (['bundle' => ['ri-stack-line', 'Bundle', 'Polo + Jeans for Rs. 2,999'], 'bxgy' => ['ri-gift-2-line', 'Buy X, get Y free', 'Buy 2, get 1 free'], 'multibuy' => ['ri-shopping-basket-line', 'Multi-buy price', 'Any 3 T-shirts for Rs. 2,500'], 'discount' => ['ri-percent-line', 'Percent / amount off', '20% off all jeans']] as $key => [$icon, $label, $example])
                        <div class="col-6 col-md-3">
                            <label class="d-block border rounded-3 p-2 h-100 cursor-pointer {{ $form['type'] === $key ? 'border-primary bg-primary-subtle' : '' }}">
                                <input type="radio" class="d-none" wire:model.live="form.type" value="{{ $key }}">
                                <i class="{{ $icon }} fs-5 text-primary"></i>
                                <div class="fw-semibold small">{{ $label }}</div>
                                <div class="small text-muted">{{ $example }}</div>
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="col-md-7">
                <label class="form-label">Deal name</label>
                <input wire:model="form.name" class="form-control @error('form.name') is-invalid @enderror" placeholder="{{ ['bundle' => 'Polo + Jeans combo', 'bxgy' => 'T-shirts: buy 2 get 1 free', 'multibuy' => 'Any 3 T-shirts', 'discount' => 'Denim week'][$form['type']] ?? '' }}">
                @error('form.name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Shown on receipts, in the bag and on the store's Deals page.</div>
            </div>
            <div class="col-md-5">
                <label class="form-label">Works in</label>
                <select wire:model="form.channel" class="form-select">@foreach (Deal::CHANNELS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            </div>

            @if ($form['type'] === 'bundle')
                <div class="col-md-5">
                    <label class="form-label">Price for the whole bundle</label>
                    <div class="input-group"><span class="input-group-text">{{ tenant()->currency_symbol }}</span><input wire:model="form.price" type="number" min="1" step="1" class="form-control @error('form.price') is-invalid @enderror" placeholder="2999"></div>
                    @error('form.price')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            @elseif ($form['type'] === 'bxgy')
                <div class="col-6 col-md-3">
                    <label class="form-label">Buy</label>
                    <input wire:model="form.buy_qty" type="number" min="1" max="50" class="form-control @error('form.buy_qty') is-invalid @enderror">
                    @error('form.buy_qty')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label">Get free</label>
                    <input wire:model="form.get_qty" type="number" min="1" max="50" class="form-control @error('form.get_qty') is-invalid @enderror">
                    @error('form.get_qty')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6 small text-muted align-self-end">The cheapest pieces of each group are the free ones.</div>
            @elseif ($form['type'] === 'multibuy')
                <div class="col-6 col-md-3">
                    <label class="form-label">Any</label>
                    <div class="input-group"><input wire:model="form.buy_qty" type="number" min="2" max="50" class="form-control @error('form.buy_qty') is-invalid @enderror"><span class="input-group-text">pcs</span></div>
                    @error('form.buy_qty')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label">For</label>
                    <div class="input-group"><span class="input-group-text">{{ tenant()->currency_symbol }}</span><input wire:model="form.price" type="number" min="1" step="1" class="form-control @error('form.price') is-invalid @enderror" placeholder="2500"></div>
                    @error('form.price')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            @else
                <div class="col-6 col-md-4">
                    <label class="form-label">Discount</label>
                    <select wire:model.live="form.discount_type" class="form-select"><option value="percent">Percent off</option><option value="fixed">Amount off each piece</option></select>
                </div>
                <div class="col-6 col-md-4">
                    <label class="form-label">{{ $form['discount_type'] === 'percent' ? 'Percent' : 'Amount' }}</label>
                    <div class="input-group">
                        @if ($form['discount_type'] !== 'percent')<span class="input-group-text">{{ tenant()->currency_symbol }}</span>@endif
                        <input wire:model="form.discount_value" type="number" min="1" step="0.01" class="form-control @error('form.discount_value') is-invalid @enderror">
                        @if ($form['discount_type'] === 'percent')<span class="input-group-text">%</span>@endif
                    </div>
                    @error('form.discount_value')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            @endif

            <div class="col-12">
                <label class="form-label mb-1">{{ $form['type'] === 'bundle' ? 'What goes in the bundle' : 'Products in this deal' }}</label>
                <div class="form-text mt-0 mb-2">
                    {{ $form['type'] === 'bundle' ? 'One slot per item in the set, e.g. slot 1: any Polo, slot 2: any jeans. A category covers every product in it, including ones you add later.' : 'Pick categories, products, or both. Any colour and size counts.' }}
                </div>
                <div class="vstack gap-2">
                    @foreach ($form['parts'] as $i => $part)
                        @continue($form['type'] !== 'bundle' && $i > 0)
                        <div class="border rounded-3 p-2" wire:key="part-{{ $i }}-{{ $form['type'] }}">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                @if ($form['type'] === 'bundle')
                                    <span class="fw-semibold small">Slot {{ $i + 1 }}</span>
                                    <div class="input-group input-group-sm" style="width: 120px">
                                        <input wire:model="form.parts.{{ $i }}.quantity" type="number" min="1" max="20" class="form-control" aria-label="Pieces from slot {{ $i + 1 }}">
                                        <span class="input-group-text">pcs</span>
                                    </div>
                                    @if (count($form['parts']) > 1)
                                        <button type="button" class="btn btn-sm btn-light-danger ms-auto" wire:click="removePart({{ $i }})" title="Remove slot"><i class="ri-close-line"></i></button>
                                    @endif
                                @endif
                            </div>
                            <div class="d-flex flex-wrap gap-1 mb-2">
                                @foreach ($categories as $catId => $catName)
                                    <button type="button" wire:click="toggleCategory({{ $i }}, {{ $catId }})"
                                            class="chip chip-sm {{ in_array((int) $catId, array_map('intval', $part['category_ids'] ?? []), true) ? 'active' : '' }}">{{ $catName }}</button>
                                @endforeach
                            </div>
                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                @foreach ($part['product_ids'] ?? [] as $pid)
                                    <span class="badge bg-primary-subtle text-primary d-inline-flex align-items-center gap-1 py-2">
                                        {{ $productNames[$pid] ?? 'Product #'.$pid }}
                                        <button type="button" class="btn btn-link p-0 text-primary lh-1" wire:click="removeProduct({{ $i }}, {{ $pid }})" aria-label="Remove"><i class="ri-close-line"></i></button>
                                    </span>
                                @endforeach
                                <div style="min-width: 220px; flex: 1">
                                    <x-combobox search="searchProducts" placeholder="Add a product…" size="sm"
                                                x-on:combobox-selected="$wire.addProduct({{ $i }}, $event.detail.id); clear()" />
                                </div>
                            </div>
                            @error('form.parts.'.$i)<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                    @if ($form['type'] === 'bundle' && count($form['parts']) < 6)
                        <button type="button" class="btn btn-sm btn-light-primary align-self-start" wire:click="addPart"><i class="ri-add-line me-1"></i>Add a slot</button>
                    @endif
                </div>
            </div>

            <div class="col-sm-4">
                <label class="form-label">Max per bill</label>
                <input wire:model="form.max_per_bill" type="number" min="1" max="100" class="form-control @error('form.max_per_bill') is-invalid @enderror" placeholder="No limit">
                <div class="form-text">{{ $form['type'] === 'discount' ? 'Pieces' : 'Times' }} the deal can apply to one bill.</div>
            </div>
            <div class="col-sm-4"><label class="form-label">Starts</label><input wire:model="form.starts_at" type="date" class="form-control"></div>
            <div class="col-sm-4">
                <label class="form-label">Ends</label>
                <input wire:model="form.expires_at" type="date" class="form-control @error('form.expires_at') is-invalid @enderror">
                @error('form.expires_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12"><div class="form-check form-switch"><input wire:model="form.is_active" class="form-check-input" type="checkbox" id="deal-active"><label class="form-check-label" for="deal-active">Active</label></div></div>
        </form>
        <x-slot:footer>
            <button type="button" class="btn btn-light" x-on:click="$dispatch('close-modal', { name: 'deal' })">Cancel</button>
            <button type="submit" form="deal-form" class="btn btn-primary">Save deal</button>
        </x-slot:footer>
    </x-modal>
</div>
