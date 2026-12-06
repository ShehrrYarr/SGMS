<?php

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Sale;
use App\Models\Till;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Tills: every device that has opened the POS registers itself as a till of
 * its branch, with its own invoice series. The owner names them and retires
 * a lost or replaced device (it registers as a new till if it comes back).
 */
new #[Layout('layouts.app')] #[Title('Tills')] class extends Component {
    use InteractsWithUi;

    public ?int $editId = null;

    public string $name = '';

    public bool $showRetired = false;

    public function edit(int $id): void
    {
        $till = Till::query()->findOrFail($id);
        $this->editId = $till->id;
        $this->name = (string) $till->name;
    }

    public function save(): void
    {
        $this->validate(['name' => ['nullable', 'string', 'max:60']]);
        Till::query()->findOrFail($this->editId)->update(['name' => trim($this->name) ?: null]);
        $this->editId = null;
        $this->toast('Till renamed.');
    }

    public function retire(int $id): void
    {
        $till = Till::query()->findOrFail($id);
        $till->update(['retired_at' => now()]);
        $this->toast("{$till->label} retired. If the device opens the POS again it becomes a new till.");
    }

    public function with(): array
    {
        $tills = Till::query()->with('branch:id,name,code')
            ->when(! $this->showRetired, fn ($q) => $q->whereNull('retired_at'))
            ->withCount('sales')
            ->orderBy('branch_id')->orderBy('number')
            ->get();

        return [
            'tills' => $tills,
            'offline' => Sale::query()->where('made_offline', true)->whereNotNull('till_id')
                ->selectRaw('till_id, COUNT(*) cnt')->groupBy('till_id')->pluck('cnt', 'till_id'),
        ];
    }
}; ?>

<div>
    <x-page-header title="Tills" subtitle="Each device that opens the POS is a till with its own invoice numbers, so it can keep selling offline." :breadcrumbs="['Dashboard' => route('app.dashboard'), 'Settings' => route('app.settings'), 'Tills' => null]">
        <x-slot:actions>
            <div class="form-check form-switch mb-0 align-self-center">
                <input class="form-check-input" type="checkbox" id="show-retired" wire:model.live="showRetired">
                <label class="form-check-label" for="show-retired">Show retired</label>
            </div>
        </x-slot:actions>
    </x-page-header>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover mb-0 table-stack align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Till</th>
                        <th>Branch</th>
                        <th>Numbers</th>
                        <th class="text-center">Sales</th>
                        <th>Last seen</th>
                        <th>Last offline sync</th>
                        <th class="text-end"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tills as $till)
                        <tr wire:key="till-{{ $till->id }}" @class(['opacity-50' => $till->isRetired()])>
                            <td data-label="Till">
                                @if ($editId === $till->id)
                                    <form class="d-flex gap-1" wire:submit="save">
                                        <input type="text" class="form-control form-control-sm" wire:model="name" placeholder="Till {{ $till->number }}" maxlength="60" style="max-width: 180px" autofocus>
                                        <button class="btn btn-sm btn-primary"><i class="ri-check-line"></i></button>
                                        <button type="button" class="btn btn-sm btn-light" wire:click="$set('editId', null)"><i class="ri-close-line"></i></button>
                                    </form>
                                @else
                                    <div class="fw-semibold">{{ $till->label }}</div>
                                    <small class="text-muted d-block" title="{{ $till->device_label }}">{{ $till->device_name }}</small>
                                @endif
                            </td>
                            <td data-label="Branch"><span class="badge bg-light text-body border">{{ $till->branch?->code }}</span> {{ $till->branch?->name }}</td>
                            <td data-label="Numbers" class="small">
                                <code>{{ $till->invoiceNumber(max(1, $till->last_sale_no)) }}</code>
                                <div class="text-muted">{{ number_format($till->last_sale_no) }} {{ \Illuminate\Support\Str::plural('sale', $till->last_sale_no) }} · {{ number_format($till->last_return_no) }} {{ \Illuminate\Support\Str::plural('return', $till->last_return_no) }}</div>
                            </td>
                            <td data-label="Sales" class="text-md-center">{{ number_format($till->sales_count) }}@if ($offline[$till->id] ?? 0)<div class="small text-muted">{{ $offline[$till->id] }} offline</div>@endif</td>
                            <td data-label="Last seen" class="small">{{ $till->last_seen_at?->diffForHumans() ?? '—' }}</td>
                            <td data-label="Last offline sync" class="small">{{ $till->last_synced_at?->diffForHumans() ?? '—' }}</td>
                            <td class="text-end text-nowrap td-actions" data-label="">
                                @if ($till->isRetired())
                                    <span class="badge bg-secondary-subtle text-secondary">Retired {{ $till->retired_at->format('d M Y') }}</span>
                                @else
                                    <button type="button" class="btn btn-sm btn-light-primary" wire:click="edit({{ $till->id }})" title="Rename"><i class="ri-edit-line"></i></button>
                                    <button type="button" class="btn btn-sm btn-light-danger" wire:click="retire({{ $till->id }})" wire:confirm="Retire {{ $till->label }}? Use this for a lost or replaced device. Its numbers are never reused; if it opens the POS again it registers as a new till." title="Retire"><i class="ri-forbid-line"></i></button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7"><x-empty-state icon="ri-computer-line" title="No tills yet" text="A device becomes a till the first time it opens the POS while online." /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
