@extends('layouts.app')

@section('title', $payment->document_no)
@section('steps')<x-document-steps :document="$payment" />@endsection
@section('subheading')
    {{ $payment->paid_at->format(setting('date_format', 'Y-m-d')) }}
    · {{ App\Models\Payment::methodName($payment->payment_method) }}
@endsection

@section('actions')

    @can('payments.edit')
        <a href="{{ route('payments.edit', $payment) }}" class="btn btn-outline-secondary">
            <i class="bi bi-pencil me-1"></i>{{ __('Edit') }}
        </a>
    @endcan

    @can('payments.delete')
        {{-- Section 8b: removing the payment puts the debt back. --}}
        @php
            // What goes back on is what it settled — on a dollar purchase, its
            // dollars. Two literal sentences, so translations:check sees both.
            $undone = [
                'document' => $payment->document_no,
                'amount' => $payment->foreign_amount !== null && $payment->payable instanceof App\Models\Purchase && $payment->payable->owedIn()
                    ? $payment->payable->inItsCurrency($payment->foreign_amount)
                    : money($payment->amount, in: $lens),
            ];
            $confirm = $payment->isOnAccount()
                ? __('Delete :document? :amount comes off what the supplier is holding for you.', $undone)
                : __('Delete :document? :amount goes back onto what is owed.', $undone);
        @endphp
        <form action="{{ route('payments.destroy', $payment) }}" method="POST"
              onsubmit="return confirm(@js($confirm))">
            @csrf
            @method('DELETE')
            <x-return-to />
            <button class="btn btn-outline-danger">
                <i class="bi bi-trash me-1"></i>{{ __('Delete payment') }}
            </button>
        </form>
    @endcan
@endsection

@section('back')
    <x-back-link :to="route('payments.index')" :label="__('Payments')" remember="payments" permission="payments.view" />
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header">{{ __('Payment') }}</div>
                <div class="card-body">
                    {{-- Section 4: the amount is always positive and the direction
                         carries the sign, so the direction is what to read first. --}}
                    <div class="d-flex align-items-baseline justify-content-between mb-3">
                        <span class="text-secondary">
                            {{-- Section 7: paid from what the supplier holds —
                                 no money moved, so the till is not mentioned. --}}
                            @if($payment->payment_method === App\Models\Payment::METHOD_CREDIT)
                                {{ __('Paid from the credit with the supplier') }}
                            @else
                                {{ $payment->direction === App\Models\Payment::DIRECTION_IN
                                    ? __('Money into the till')
                                    : __('Money out of the till') }}
                            @endif
                        </span>
                        <span class="fs-3 fw-semibold money {{ $payment->direction === App\Models\Payment::DIRECTION_IN ? 'text-success' : 'text-danger' }}">
                            {{ $payment->direction === App\Models\Payment::DIRECTION_IN ? '+' : '−' }}{{ money($payment->amount, in: $lens) }}
                        </span>
                    </div>

                    <dl class="row mb-0 small">
                        <dt class="col-sm-4 text-secondary fw-normal">{{ __('Against') }}</dt>
                        <dd class="col-sm-8">
                            <x-document-link :document="$payment->payable"
                                             :type="$payment->payable_type"
                                             :id="$payment->payable_id" />
                        </dd>

                        {{-- One of several taken at once — Section 9, 2026-12-02. --}}
                        @if($payment->receipt_no)
                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('Receipt') }}</dt>
                            <dd class="col-sm-8">
                                <a href="{{ route('receipts.show', $payment->receipt_no) }}" class="app-code" dir="ltr">{{ $payment->receipt_no }}</a>
                            </dd>
                        @endif

                        {{-- Section 7, *Money the supplier keeps*: against no
                             purchase — the supplier holds it, or handed it back. --}}
                        @if($payment->isOnAccount())
                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('On account') }}</dt>
                            <dd class="col-sm-8">
                                {{ $payment->direction === App\Models\Payment::DIRECTION_OUT
                                    ? __('Kept by the supplier, for the purchases after this')
                                    : __('Money back from the supplier') }}
                            </dd>
                        @endif

                        @if($party && ! $payment->isOnAccount())
                            <dt class="col-sm-4 text-secondary fw-normal">
                                {{ $party instanceof App\Models\Customer ? __('Customer') : __('Supplier') }}
                            </dt>
                            <dd class="col-sm-8">
                                <x-document-link :document="$party" :kind="false" />
                            </dd>
                        @endif

                        {{-- Section 6: a payment on a dollar purchase — what was
                             typed, the rate of the day, and what that rate cost
                             beyond the purchase's own. --}}
                        @if($payment->foreign_amount !== null && $payment->payable instanceof App\Models\Purchase && $payment->payable->owedIn())
                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('Paid in :code', ['code' => $payment->payable->owedIn()->code]) }}</dt>
                            <dd class="col-sm-8">
                                <span class="money">{{ $payment->payable->inItsCurrency($payment->foreign_amount) }}</span>
                                · {{ __('at :rate', ['rate' => number_format((int) $payment->exchange_rate)]) }}
                            </dd>

                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('Settled of the purchase') }}</dt>
                            <dd class="col-sm-8 money text-start">{{ money($payment->settled(), in: $lens) }}</dd>

                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('Dollar rate difference') }}</dt>
                            <dd class="col-sm-8 {{ $payment->rate_difference > 0 ? 'text-danger' : ($payment->rate_difference < 0 ? 'text-success' : '') }}">
                                @if($payment->rate_difference === 0)
                                    {{ __('None') }}
                                @elseif($payment->rate_difference > 0)
                                    {{ __(':amount more than the purchase cost — a loss', ['amount' => money($payment->rate_difference, in: $lens)]) }}
                                @else
                                    {{ __(':amount less than the purchase cost — a gain', ['amount' => money(-$payment->rate_difference, in: $lens)]) }}
                                @endif
                            </dd>
                        @endif

                        <dt class="col-sm-4 text-secondary fw-normal">{{ __('Method') }}</dt>
                        <dd class="col-sm-8">{{ App\Models\Payment::methodName($payment->payment_method) }}</dd>

                        <dt class="col-sm-4 text-secondary fw-normal">{{ __('Date') }}</dt>
                        <dd class="col-sm-8" dir="ltr">
                            {{ $payment->paid_at->format(setting('date_format', 'Y-m-d')) }}
                        </dd>

                        <dt class="col-sm-4 text-secondary fw-normal">{{ __('Recorded by') }}</dt>
                        <dd class="col-sm-8">{{ $payment->user->name }}</dd>

                        @if($payment->notes)
                            <dt class="col-sm-4 text-secondary fw-normal">{{ __('Notes') }}</dt>
                            <dd class="col-sm-8 mb-0">{{ $payment->notes }}</dd>
                        @endif
                    </dl>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            {{-- What this payment left behind on the document it was against.
                 A payment is only ever read to answer "and what is still due?"
                 A return has no running balance of its own — it is settled in
                 one movement — so only the two documents that carry one show it. --}}
            @if($creditHeld !== null)
                <div class="card">
                    <div class="card-header">{{ __('The supplier now') }}</div>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between fw-semibold">
                            <span>{{ __('Holding for you') }}</span>
                            <span class="money">{{ money($creditHeld, in: $lens) }}</span>
                        </li>
                    </ul>
                </div>
            @elseif($payment->payable)
                <div class="card">
                    <div class="card-header">{{ __('The document now') }}</div>
                    <ul class="list-group list-group-flush">
                        <li class="list-group-item d-flex justify-content-between">
                            <span class="text-secondary">{{ __('Total') }}</span>
                            <span class="money">{{ money($payment->payable->total_amount, false, $lens) }}</span>
                        </li>
                        @if(method_exists($payment->payable, 'amountDue'))
                            <li class="list-group-item d-flex justify-content-between fw-semibold">
                                <span>{{ __('Due') }}</span>
                                <span class="money">
                                    @if($payment->payable instanceof App\Models\Purchase && $payment->payable->owedIn())
                                        {{ $payment->payable->inItsCurrency((int) $payment->payable->foreignDue()) }}
                                    @else
                                        {{ money($payment->payable->amountDue(), in: $lens) }}
                                    @endif
                                </span>
                            </li>
                        @endif
                    </ul>
                </div>
            @endif
        </div>
    </div>
<x-record-history :for="$payment" />
@endsection
