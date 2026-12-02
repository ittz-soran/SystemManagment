@extends('layouts.print')

{{--
    The paper the customer takes away — Section 9, Soran, 2026-12-02: one
    receipt for one payment, however many invoices it went on. In the shop's own
    money, as everything printed is (Section 2b).
--}}

@php
    $party = $receipt->party;
    $name = $party instanceof App\Models\Customer ? $party->displayName() : $party?->name;
@endphp

@section('title', $receipt->number)
@section('doc-title', __('Receipt'))
@section('doc-number', $receipt->number)
@section('doc-date', $receipt->paid_at->format(setting('date_format', 'Y-m-d')))

@section('content')
    <div class="mb-3">
        <div class="small text-uppercase">{{ $receipt->from_customer ? __('Received from') : __('Paid to') }}</div>
        <div class="fw-semibold">{{ $name }}</div>
        <div class="small">{{ __('Method') }}: {{ Str::headline($receipt->method) }}</div>
    </div>

    <table class="table table-sm">
        <thead>
        <tr>
            <th>#</th>
            <th>{{ $receipt->from_customer ? __('Invoice') : __('Purchase') }}</th>
            <th>{{ __('Payment') }}</th>
            <th class="money">{{ __('Amount') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($receipt->payments as $payment)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td dir="ltr">{{ $payment->payable?->document_no ?? '—' }}</td>
                <td dir="ltr">{{ $payment->document_no }}</td>
                <td class="money">{{ money($payment->amount, false) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
        <tr class="fw-bold">
            <td colspan="3" class="text-end">{{ __('Total') }}</td>
            <td class="money">{{ money($receipt->total) }}</td>
        </tr>
        </tfoot>
    </table>

    {{-- In words, as on the invoice: a digit can be changed with a pen. --}}
    <div class="fw-semibold mb-3">{{ App\Support\AmountInWords::for($receipt->total) }}</div>

    @if($party)
        <div class="fw-semibold">
            {{ $receipt->from_customer ? __('Still owes the shop') : __('The shop still owes') }}:
            <span class="money">{{ money($party->balance) }}</span>
        </div>
        <div class="small">{{ __('As at :date', ['date' => now()->format(setting('date_format', 'Y-m-d'))]) }}</div>
    @endif

    @if($receipt->notes)
        <div class="small mt-3">{{ __('Notes') }}: {{ $receipt->notes }}</div>
    @endif
@endsection
