@extends('layouts.app')

{{--
    A receipt — Section 9, Soran, 2026-12-02. Not a document of its own: the
    payments that carry this number, read live, so correcting one of them on
    its own page changes this with it.
--}}

@php
    $party = $receipt->party;
    $name = $party instanceof App\Models\Customer ? $party->displayName() : $party?->name;
    $partyUrl = match (true) {
        $party instanceof App\Models\Customer => route('customers.show', $party),
        $party instanceof App\Models\Supplier => route('suppliers.show', $party),
        default => route('payments.index'),
    };
@endphp

@section('title', $receipt->number)
@section('subheading')
    {{ $receipt->paid_at->format(setting('date_format', 'Y-m-d')) }}
    · {{ Str::headline($receipt->method) }}
@endsection

@section('actions')
    <a href="{{ route('receipts.print', $receipt->number) }}" class="btn btn-outline-secondary" target="_blank">
        <i class="bi bi-printer me-1"></i>{{ __('Print') }}
    </a>

    @can('payments.delete')
        {{-- Section 8b: every payment on it is reversed, as if deleted one by
             one — all of them, or none. --}}
        <form action="{{ route('receipts.destroy', $receipt->number) }}" method="POST"
              onsubmit="return confirm(@js(__('Delete :document? Its :count payments are deleted and :amount goes back onto what is owed.', [
                  'document' => $receipt->number,
                  'count' => $receipt->payments->count(),
                  'amount' => money($receipt->total, in: $lens),
              ])))">
            @csrf
            @method('DELETE')
            <x-return-to />
            <button class="btn btn-outline-danger">
                <i class="bi bi-trash me-1"></i>{{ __('Delete receipt') }}
            </button>
        </form>
    @endcan
@endsection

@section('back')
    <x-back-link :to="$partyUrl" :label="$name ?? __('Payments')" />
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header">
                    @if($party)
                        {{ $receipt->from_customer ? __('Received from') : __('Paid to') }}
                        <x-document-link :document="$party" :kind="false" />
                    @else
                        {{ __('Payments') }}
                    @endif
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                        <tr>
                            <th>{{ __('Payment') }}</th>
                            <th>{{ __('Against') }}</th>
                            <th class="money">{{ __('Amount') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($receipt->payments as $payment)
                            <tr data-receipt-payment="{{ $payment->document_no }}">
                                <td><x-document-link :document="$payment" :kind="false" /></td>
                                <td>
                                    <x-document-link :document="$payment->payable"
                                                     :type="$payment->payable_type"
                                                     :id="$payment->payable_id" :kind="false" />
                                </td>
                                <td class="money">{{ money($payment->amount, false, $lens) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                        <tr class="fw-semibold">
                            <td colspan="2">{{ __('Total') }}</td>
                            <td class="money" id="receipt-total">{{ money($receipt->total, false, $lens) }}</td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card">
                <ul class="list-group list-group-flush">
                    <li class="list-group-item d-flex justify-content-between align-items-baseline">
                        <span class="text-secondary">
                            {{ $receipt->from_customer ? __('Money into the till') : __('Money out of the till') }}
                        </span>
                        <span class="fs-4 fw-semibold money {{ $receipt->from_customer ? 'text-success' : 'text-danger' }}">
                            {{ money($receipt->total, in: $lens) }}
                        </span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span class="text-secondary">{{ __('Method') }}</span>
                        <span>{{ Str::headline($receipt->method) }}</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between">
                        <span class="text-secondary">{{ __('Recorded by') }}</span>
                        <span>{{ $receipt->user?->name }}</span>
                    </li>
                    @if($receipt->notes)
                        <li class="list-group-item d-flex justify-content-between gap-3">
                            <span class="text-secondary">{{ __('Notes') }}</span>
                            <span class="text-end">{{ $receipt->notes }}</span>
                        </li>
                    @endif
                    {{-- The balance today, not on the receipt's date: what
                         somebody holding this paper wants to know. --}}
                    @if($party)
                        <li class="list-group-item d-flex justify-content-between fw-semibold">
                            <span>{{ $receipt->from_customer ? __('Owes the shop now') : __('The shop owes now') }}</span>
                            <span class="money" id="receipt-balance">{{ money($party->balance, in: $lens) }}</span>
                        </li>
                    @endif
                </ul>
            </div>
        </div>
    </div>
@endsection
