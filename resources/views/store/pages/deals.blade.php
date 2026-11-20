@extends('layouts.store')

@php($sf = storefront())

@section('title', 'Deals')
@section('description', 'Bundles, multi-buys and offers at '.$sf->name().'. Deals are applied in your bag automatically.')

@section('content')
<div class="sf-container sf-deals-page">
    <h1 class="sf-page-title">Deals</h1>
    <p class="sf-muted sf-deals-page__lead">Add the items to your bag and the deal is applied automatically. If more than one deal fits, you get the bigger saving.</p>

    @forelse ($deals as $row)
        @php($deal = $row['deal'])
        <section class="sf-deal" id="deal-{{ $deal->id }}" aria-labelledby="deal-{{ $deal->id }}-title">
            <header class="sf-deal__head">
                <span class="sf-deal__offer"><x-store.icon name="tag" /> {{ $deal->offer }}</span>
                <h2 class="sf-deal__title" id="deal-{{ $deal->id }}-title">{{ $deal->name }}</h2>
                <p class="sf-muted sf-small">
                    @switch($deal->type)
                        @case('bundle') Pick {{ $row['parts']->map(fn ($p) => $p['quantity'])->implode(' + ') }} from the groups below and pay {{ $sf->price($deal->price) }} for the set. @break
                        @case('bxgy') Add {{ $deal->buy_qty + $deal->get_qty }} of these to your bag; the cheapest {{ $deal->get_qty > 1 ? $deal->get_qty.' are' : 'one is' }} free. @break
                        @case('multibuy') Mix and match any {{ $deal->buy_qty }} of these for {{ $sf->price($deal->price) }}. @break
                        @default {{ $deal->offer }} on every piece of these products. @break
                    @endswitch
                    @if ($deal->max_per_bill) Up to {{ $deal->max_per_bill }} {{ $deal->type === 'discount' ? 'pieces' : 'times' }} per order. @endif
                    @if ($deal->expires_at) Ends {{ $deal->expires_at->format('j M') }}. @endif
                </p>
            </header>

            @foreach ($row['parts'] as $i => $part)
                @continue($part['products']->isEmpty())
                @if ($row['parts']->count() > 1)
                    <h3 class="sf-deal__part">{{ $i + 1 }}. Pick {{ $part['quantity'] }}</h3>
                @endif
                <div class="sf-grid sf-grid--listing">
                    @foreach ($part['products']->take(12) as $product)
                        @include($sf->view('card'), ['product' => $product])
                    @endforeach
                </div>
            @endforeach
        </section>
    @empty
        <div class="sf-empty">
            <x-store.icon name="tag" class="sf-empty__icon" />
            <p class="sf-empty__title">No deals running right now</p>
            <p class="sf-muted">Check back soon, or browse what's on sale.</p>
            <a href="{{ route('store.shop', ['sale' => 1]) }}" class="sf-btn sf-btn--accent">See the sale</a>
        </div>
    @endforelse
</div>
@endsection
