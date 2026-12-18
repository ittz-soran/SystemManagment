@extends('layouts.app')

@php
    // Section 7, *Money the supplier keeps*: money back on account is against
    // the supplier, who has a name and no document number.
    $onAccount = $payable instanceof App\Models\Supplier;
    $label = App\Support\DocumentLink::label($payable, $payableType, $payable->id);
    $isPurchase = $payable instanceof App\Models\Purchase;
@endphp

@section('title', $onAccount ? __('Money back from the supplier') : __('Record a payment'))
@section('subheading', $onAccount ? $context['party'] : $label.' · '.$context['party'])

@section('back')
    {{-- The payable is a sale, a purchase, either return or a supplier, so the
         URL comes from the one place that knows how to link each of them. --}}
    <x-back-link :to="$backUrl" :label="$label" />
@endsection

@section('actions')
@endsection

@section('content')
    {{-- ⚠️ Both halves of this screen: the box takes the chosen currency and
         the figures on the right are read in it. What is stored is dinars. --}}
    @unless($owed)
        <x-lens-note :lens="$lens" />
    @endunless

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-body">
                    <form action="{{ route('payments.store') }}" method="POST" data-guard-submit id="payment-form">
                        @csrf
                        <input type="hidden" name="payable_type" value="{{ $payableType }}">
                        <input type="hidden" name="payable_id" value="{{ $payable->id }}">

                        @if($owed)
                            {{-- Section 6: a purchase owed in dollars is paid in
                                 dollars, at the rate of the day, and always out. --}}
                            @include('payments.partials.in-dollars', [
                                'owed' => $owed,
                                'value' => max(0, $owed['due']),
                                'rate' => $owed['todaysRate'],
                            ])

                            <div class="mb-3 small text-secondary">
                                <i class="bi bi-box-arrow-up-right me-1"></i>{{ __('Money out of the till — paying the supplier. Money back from them goes through a purchase return.') }}
                            </div>
                        @else
                        <div class="mb-3">
                            <label for="amount" class="form-label">{{ __('Amount') }}</label>
                            <x-money-input name="amount" :lens="$lens" :min="1"
                                           :value="$onAccount ? max(0, (int) $creditHeld) : ($context['due'] > 0 ? $context['due'] : $context['total'])"
                                           required autofocus
                                           :data-numpad="__('Amount')" />
                            {{-- Section 4: the amount is ALWAYS positive; the
                                 direction says which way it moved. --}}
                            <div class="form-text">{{ __('Always a positive number. The direction below says which way it moved.') }}</div>
                        </div>

                        @if($onAccount)
                            {{-- Money back is always in: what the supplier keeps
                                 is written by paying a purchase past what it owes. --}}
                            <input type="hidden" name="direction" value="in">
                            <div class="mb-3 small text-secondary">
                                <i class="bi bi-cash-coin me-1"></i>{{ $context['hint'] }}
                            </div>
                        @else
                        <div class="mb-3">
                            <label for="direction" class="form-label">{{ __('Direction') }}</label>
                            <select id="direction" name="direction" class="form-select">
                                <option value="in" @selected(old('direction', $context['direction']) === 'in')>
                                    {{ __('In — money arriving in the till') }}
                                </option>
                                <option value="out" @selected(old('direction', $context['direction']) === 'out')>
                                    {{ __('Out — money leaving the till') }}
                                </option>
                            </select>
                            <div class="form-text">{{ $context['hint'] }}</div>
                        </div>
                        @endif
                        @endif

                        <div class="mb-3">
                            <label for="payment_method" class="form-label">{{ __('Method') }}</label>
                            <select id="payment_method" name="payment_method" class="form-select">
                                @foreach(App\Models\Payment::MONEY_METHODS as $method)
                                    <option value="{{ $method }}" @selected(old('payment_method') === $method)>{{ App\Models\Payment::methodName($method) }}</option>
                                @endforeach
                                {{-- Section 7: by hand — the money the supplier is
                                     holding pays this purchase. Offered only while
                                     they hold some. --}}
                                @if($isPurchase && ! $owed && $creditHeld > 0)
                                    <option value="credit" @selected(old('payment_method') === 'credit')>
                                        {{ __('Credit with the supplier — holding :amount', ['amount' => money($creditHeld, in: $lens)]) }}
                                    </option>
                                @endif
                            </select>
                        </div>

                        {{-- Section 7, *Money the supplier keeps*, Soran,
                             2026-12-18: past what the purchase owes, the screen
                             asks what became of the rest, and the save is
                             refused without an answer. Shown by the script
                             below, the moment the amount passes the due. --}}
                        @if($isPurchase && ! $owed)
                            <fieldset class="mb-3" id="the-rest" hidden
                                      data-due="{{ max(0, (int) $context['due']) }}"
                                      data-rate="{{ $lens?->forScript()['rate'] ?? 1 }}">
                                <legend class="fs-6 fw-semibold mb-2">
                                    {{ __(':document owes only :due. What happens to the rest?', [
                                        'document' => $label,
                                        'due' => money(max(0, (int) $context['due']), in: $lens),
                                    ]) }}
                                </legend>
                                <div class="list-group">
                                    <label class="list-group-item d-flex gap-2 align-items-start" for="the-rest-back">
                                        <input class="form-check-input flex-shrink-0 mt-1" type="radio" name="the_rest" value="back" id="the-rest-back"
                                               @checked(old('the_rest') === 'back')>
                                        <span>{{ __('They give it back now — only what is owed is recorded') }}</span>
                                    </label>
                                    <label class="list-group-item d-flex gap-2 align-items-start" for="the-rest-keep">
                                        <input class="form-check-input flex-shrink-0 mt-1" type="radio" name="the_rest" value="keep" id="the-rest-keep"
                                               @checked(old('the_rest') === 'keep')>
                                        <span>{{ __(':supplier keeps it — the account goes below zero, for the purchases after this', ['supplier' => $context['party']]) }}</span>
                                    </label>
                                </div>
                            </fieldset>
                        @endif

                        <div class="mb-3">
                            <label for="paid_at" class="form-label">{{ __('Date') }}</label>
                            <input id="paid_at" type="date" name="paid_at" class="form-control"
                                   value="{{ old('paid_at', today()->toDateString()) }}" required>
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">{{ __('Notes') }}</label>
                            <input id="notes" name="notes" class="form-control" value="{{ old('notes') }}">
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary"
                                    data-submitting-text="{{ __('Saving…') }}">{{ __('Save payment') }}</button>
                            <a href="{{ url()->previous() }}" class="btn btn-outline-secondary">{{ __('Cancel') }}</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            @if($owed)
                @include('payments.partials.owed-in-dollars', ['owed' => $owed, 'purchase' => $payable])

                {{-- Section 7, *Money the supplier keeps*: a dollar purchase
                     paid past what it owes — his PUR-00059 — takes the money
                     the supplier handed back, in dinars, at most what it is
                     overpaid by. --}}
                @if($context['due'] < 0)
                    <form action="{{ route('payments.store') }}" method="POST" class="card mt-3" data-guard-submit id="money-back-form">
                        @csrf
                        <input type="hidden" name="payable_type" value="purchase">
                        <input type="hidden" name="payable_id" value="{{ $payable->id }}">
                        <input type="hidden" name="direction" value="in">
                        <div class="card-header">{{ __('Money back from the supplier') }}</div>
                        <div class="card-body">
                            <p class="small text-secondary">
                                {{ __(':document is overpaid by :over. Money the supplier handed back is written here.', [
                                    'document' => $label,
                                    'over' => money(-$context['due'], in: $lens),
                                ]) }}
                            </p>
                            <div class="mb-3">
                                <label for="back-amount" class="form-label">{{ __('Amount') }}</label>
                                <x-money-input name="amount" id="back-amount" :lens="$lens" :min="1"
                                               :value="-$context['due']" required :data-numpad="__('Amount')" />
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col">
                                    <label for="back-method" class="form-label">{{ __('Method') }}</label>
                                    <select id="back-method" name="payment_method" class="form-select">
                                        @foreach(App\Models\Payment::MONEY_METHODS as $method)
                                            <option value="{{ $method }}">{{ App\Models\Payment::methodName($method) }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col">
                                    <label for="back-date" class="form-label">{{ __('Date') }}</label>
                                    <input id="back-date" type="date" name="paid_at" class="form-control"
                                           value="{{ today()->toDateString() }}" required>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="back-notes" class="form-label">{{ __('Notes') }}</label>
                                <input id="back-notes" name="notes" class="form-control">
                            </div>
                            <button type="submit" class="btn btn-outline-success"
                                    data-submitting-text="{{ __('Saving…') }}">{{ __('Save payment') }}</button>
                        </div>
                    </form>
                @endif
            @elseif($onAccount)
                <div class="card">
                    <div class="card-header">{{ __('The supplier') }}</div>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between fw-semibold">
                            <span>{{ __('Holding for you') }}</span>
                            <span class="money">{{ money(max(0, (int) $creditHeld), false, $lens) }}</span>
                        </li>
                    </ul>
                </div>
            @else
            <div class="card">
                <div class="card-header">{{ __('This document') }}</div>
                <ul class="list-group list-group-flush">
                    <li class="list-group-item d-flex justify-content-between">
                        <span class="text-secondary">{{ __('Total') }}</span>
                        <span class="money">{{ money($context['total'], false, $lens) }}</span>
                    </li>
                    {{-- ⚠️ Shown so the three figures ADD UP. A return settles
                         against the customer's balance rather than against this
                         document, so without this line a reader sees a 180,000
                         total, nothing paid and 135,000 due — three true numbers
                         that look like a mistake. --}}
                    @if($context['returned'] > 0)
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-secondary">{{ __('Returned') }}</span>
                            <span class="money">−{{ money($context['returned'], false, $lens) }}</span>
                        </li>
                    @endif

                    @if($context['due'] > 0 || $context['paid'] > 0)
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-secondary">{{ __('Already paid') }}</span>
                            <span class="money">{{ money($context['paid'], false, $lens) }}</span>
                        </li>
                        <li class="list-group-item d-flex justify-content-between fw-semibold">
                            <span>{{ __('Remaining') }}</span>
                            <span class="money">{{ money($context['due'], false, $lens) }}</span>
                        </li>
                    @endif

                    @if($isPurchase && $creditHeld > 0)
                        <li class="list-group-item d-flex justify-content-between text-success">
                            <span>{{ __(':supplier is holding for you', ['supplier' => $context['party']]) }}</span>
                            <span class="money">{{ money($creditHeld, false, $lens) }}</span>
                        </li>
                    @endif
                </ul>
            </div>
            @endif
        </div>
    </div>
@endsection

@if($isPurchase && ! $owed)
@push('scripts')
    <script>
        (() => {
            const rest = document.getElementById('the-rest');
            if (! rest) return;

            const form = document.getElementById('payment-form');
            const amount = form.querySelector('[name="amount"]');
            const direction = form.querySelector('[name="direction"]');
            const method = form.querySelector('[name="payment_method"]');
            const radios = [...rest.querySelectorAll('[name="the_rest"]')];
            const due = Number(rest.dataset.due);
            const rate = Number(rest.dataset.rate);

            /*
             * The question appears the moment the amount passes what the
             * purchase owes — paying out, in money. The server asks the same
             * thing and refuses a save without an answer; this only puts the
             * question where it can be answered before pressing Save.
             */
            function ask() {
                const base = Math.round(Number(amount.value || 0) * rate);
                const show = direction.value === 'out' && method.value !== 'credit' && base > due;

                rest.hidden = ! show;
                radios.forEach((radio) => { radio.required = show; });
            }

            [amount, direction, method].forEach((field) => {
                field.addEventListener('input', ask);
                field.addEventListener('change', ask);
            });

            ask();
        })();
    </script>
@endpush
@endif
