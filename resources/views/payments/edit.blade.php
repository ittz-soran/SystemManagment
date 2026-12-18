@extends('layouts.app')

@section('title', $payment->document_no)
@section('heading', __('Edit :document', ['document' => $payment->document_no]))
@section('subheading')
    @if($payable)
        <x-document-link :document="$payable" :kind="false" />
        {{-- A supplier has no displayName(): only a customer can be the
             walk-in. Asking a supplier for one took the page down on every
             payment to a supplier. --}}
        @if($party) · {{ $party instanceof App\Models\Customer ? $party->displayName() : $party->name }} @endif
    @endif
@endsection

@section('back')
    <x-back-link :to="route('payments.show', $payment)" :label="$payment->document_no"
                 permission="payments.view" />
@endsection

@section('actions')
@endsection

@section('content')
    {{-- ⚠️ An edit is where the untouched-field rule earns its keep: opened in
         dollars, saved with only the date changed, the amount must come back
         out of this box exactly as it went in. See App\Support\MoneyInput. --}}
    @unless($owed)
        <x-lens-note :lens="$lens" />
    @endunless

    {{-- Section 8: an edit reverses what the payment did to the ledger and
         posts it again with the new figures, so the balance ends where it would
         have if the figure had been right the first time. The document it is
         against is not part of it — a payment pointed somewhere else is a
         different payment. --}}
    <div class="row">
        <div class="col-lg-6">
            <form action="{{ route('payments.update', $payment) }}" method="POST" class="card" data-guard-submit>
                @csrf
                @method('PUT')

                <div class="card-header">{{ __('Payment') }}</div>

                <div class="card-body">
                    @if($payable)
                        <div class="mb-3">
                            <div class="form-label">{{ __('Against') }}</div>
                            <div class="form-control-plaintext">
                                <x-document-link :document="$payable" :kind="false" />
                            </div>
                        </div>
                    @endif

                    @if($owed)
                        {{-- Section 6: corrected in dollars, as it was paid.
                             The dinars it settled go back first, and it settles
                             again as if the other payments were all there were. --}}
                        @include('payments.partials.in-dollars', [
                            'owed' => $owed,
                            'value' => $payment->foreign_amount,
                            'rate' => $payment->exchange_rate,
                        ])
                    @else
                    <div class="mb-3">
                        <label for="amount" class="form-label">{{ __('Amount') }}</label>
                        <x-money-input name="amount" :lens="$lens" :min="1" :value="$payment->amount"
                                       required :data-numpad="__('Amount')" />
                        {{-- Section 4: the amount is ALWAYS positive; the
                             direction says which way it moved. --}}
                        <div class="form-text">{{ __('Always a positive number. The direction below says which way it moved.') }}</div>
                    </div>

                    @if($payment->isOnAccount() || $payment->payment_method === App\Models\Payment::METHOD_CREDIT)
                        {{-- Section 7: what the supplier kept, money back, and a
                             purchase paid from credit each go one way only. --}}
                        <input type="hidden" name="direction" value="{{ $payment->direction }}">
                    @else
                    <div class="mb-3">
                        <label for="direction" class="form-label">{{ __('Direction') }}</label>
                        <select id="direction" name="direction" class="form-select">
                            <option value="in" @selected(old('direction', $payment->direction) === 'in')>
                                {{ __('In — money arriving in the till') }}
                            </option>
                            <option value="out" @selected(old('direction', $payment->direction) === 'out')>
                                {{ __('Out — money leaving the till') }}
                            </option>
                        </select>
                    </div>
                    @endif
                    @endif

                    <div class="mb-3">
                        <label for="payment_method" class="form-label">{{ __('Method') }}</label>
                        <select id="payment_method" name="payment_method" class="form-select">
                            {{-- A payment from credit stays one, and one in money
                                 cannot become one (Section 7) — so each is only
                                 offered what it can be. --}}
                            @foreach($payment->payment_method === App\Models\Payment::METHOD_CREDIT ? [App\Models\Payment::METHOD_CREDIT] : App\Models\Payment::MONEY_METHODS as $value)
                                <option value="{{ $value }}" @selected(old('payment_method', $payment->payment_method) === $value)>
                                    {{ App\Models\Payment::methodName($value) }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="paid_at" class="form-label">{{ __('Date') }}</label>
                        <input id="paid_at" type="date" name="paid_at" class="form-control" required
                               value="{{ old('paid_at', $payment->paid_at->toDateString()) }}">
                    </div>

                    <div>
                        <label for="notes" class="form-label">{{ __('Notes') }}</label>
                        <input id="notes" name="notes" class="form-control"
                               value="{{ old('notes', $payment->notes) }}">
                    </div>
                </div>

                <div class="card-footer d-flex justify-content-end gap-2">
                    <a href="{{ route('payments.show', $payment) }}"
                       class="btn btn-outline-secondary">{{ __('Cancel') }}</a>
                    <button type="submit" class="btn btn-primary">{{ __('Save payment') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection
