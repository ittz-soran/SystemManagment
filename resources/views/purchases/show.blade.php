@extends('layouts.app')

@section('title', $purchase->document_no)
@section('steps')<x-document-steps :document="$purchase" />@endsection
@section('subheading')
    {{ $purchase->purchase_date->format(setting('date_format', 'Y-m-d')) }} · {{ $purchase->supplier->name }}
@endsection

@section('actions')

    <a href="{{ route('purchases.print', $purchase) }}" class="btn btn-outline-secondary" target="_blank">
        <i class="bi bi-printer me-1"></i>{{ __('Print') }}
    </a>

    @can('payments.create')
        <a href="{{ route('payments.create', ['payable_type' => 'purchase', 'payable_id' => $purchase->id]) }}"
           class="btn btn-outline-primary">
            <i class="bi bi-cash-coin me-1"></i>{{ __('Record payment') }}
        </a>
    @endcan

    @can('purchase_returns.create')
        @if($purchase->status !== 'returned')
            <a href="{{ route('purchase-returns.create', $purchase) }}" class="btn btn-primary">
                <i class="bi bi-arrow-return-left me-1"></i>{{ __('Return to supplier') }}
            </a>
        @endif
    @endcan

    {{-- Delete carries its own state: a purchase whose stock has been sold can
         still be corrected, but not removed. --}}
    <x-record-actions
        :state="$lockState"
        :delete-state="$deleteState"
        :edit="route('purchases.edit', $purchase)"
        :delete="route('purchases.destroy', $purchase)"
        :delete-label="__('Delete this purchase? Its batches are removed from stock.')" />
@endsection

@section('back')
    <x-back-link :to="route('purchases.index')" :label="__('Purchase history')" remember="purchases" permission="purchases.view" />
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    <x-lock-banner :state="$lockState" />

    @if($lockState['allowed'] && ! $deleteState['allowed'])
        {{-- Section 8: "This purchase has been used in a sale. You can edit it,
             but not delete it." --}}
        <div class="alert alert-secondary d-flex align-items-center gap-2 py-2">
            <i class="bi bi-info-circle"></i>
            <span>{{ $deleteState['reason'] }}</span>
        </div>
    @endif

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>{{ __('Items') }}</span>
                    <x-status-badge :status="$purchase->status" />
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                        <tr>
                            <th>{{ __('Product') }}</th>
                            <th class="money">{{ __('Quantity') }}</th>
                            <th class="money">{{ __('Returned') }}</th>
                            <th class="money">{{ __('Unit price') }}</th>
                            <th class="money">{{ __('Total') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($purchase->items as $item)
                            <tr>
                                <td>
                                    <a href="{{ route('products.show', $item->product) }}" class="text-decoration-none">
                                        {{ $item->product->name }}
                                    </a>
                                    <div class="small text-secondary app-code">
                                        {{ $item->product->sku }}
                                        {{-- Section 2b: what was typed, if it was
                                             not the base currency. The stored
                                             figure beside it is the only one the
                                             books know. --}}
                                        @if($item->typedIn() && $item->entered_amount)
                                            · {{ __('entered as :amount :currency', [
                                                'amount' => number_format($item->typedAmount(), $item->typedIn()->decimals),
                                                'currency' => $item->typedIn()->mark(),
                                            ]) }}
                                        @endif
                                    </div>
                                </td>
                                <td class="money">{{ qty($item->quantity, $item->product->unit) }}</td>
                                <td class="money {{ $item->quantity_returned > 0 ? 'text-warning' : 'text-secondary' }}">
                                    {{ qty($item->quantity_returned, $item->product->unit) }}
                                </td>
                                <td class="money">{{ money($item->unit_price, false, $lens) }}</td>
                                <td class="money fw-semibold">{{ money($item->lineTotal(), false, $lens) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                        <tr>
                            <td colspan="4" class="text-end text-secondary">{{ __('Subtotal') }}</td>
                            <td class="money">{{ money($purchase->total_amount, false, $lens) }}</td>
                        </tr>
                        @if($purchase->discount_amount !== 0)
                            <tr>
                                <td colspan="4" class="text-end text-secondary">
                                    {{ __('Discount') }}
                                    <span class="small">{{ __('(never applied to batch costs)') }}</span>
                                </td>
                                <td class="money">−{{ money($purchase->discount_amount, false, $lens) }}</td>
                            </tr>
                        @endif
                        <tr class="fw-semibold">
                            <td colspan="4" class="text-end">{{ __('Grand total') }}</td>
                            <td class="money">{{ money($purchase->grand_total, false, $lens) }}</td>
                        </tr>
                        {{-- ⚠️ Section 2b, decision 1c: at the rate FROZEN onto
                             this document, never today's. What this purchase
                             cost in the currency it was written in does not
                             change because the market moved. --}}
                        @if($writtenIn = $purchase->writtenIn())
                            <tr class="small text-secondary">
                                <td colspan="4" class="text-end">
                                    {{ __('At the rate on this document, 1 :code = :rate', [
                                        'code' => $writtenIn->code,
                                        'rate' => money($purchase->exchange_rate, in: $lens),
                                    ]) }}
                                </td>
                                <td class="money">
                                    {{ $purchase->asWritten($purchase->grand_total) }} {{ $writtenIn->mark() }}
                                </td>
                            </tr>
                        @endif
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header">{{ __('Payments') }}</div>
                @if($payments->isEmpty())
                    <div class="card-body text-secondary small">{{ __('Nothing paid yet.') }}</div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach($payments as $payment)
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span>
                                    <span class="d-block small">
                                        <x-document-link :document="$payment" :kind="false" />
                                    </span>
                                    <span class="small text-secondary">
                                        {{ $payment->paid_at->format(setting('date_format', 'Y-m-d')) }}
                                        · {{ App\Models\Payment::methodName($payment->payment_method) }}
                                        {{-- Money back reads as money back, not as one more payment. --}}
                                        @if($payment->direction === App\Models\Payment::DIRECTION_IN)
                                            · <span class="text-success">{{ __('Money back from the supplier') }}</span>
                                        @endif
                                    </span>
                                </span>
                                <span class="text-end">
                                    <span class="money d-block {{ $payment->direction === App\Models\Payment::DIRECTION_IN ? 'text-success' : '' }}" data-payment-amount>{{ $payment->direction === App\Models\Payment::DIRECTION_IN ? '−' : '' }}{{ money($payment->amount, false, $lens) }}</span>
                                    {{-- Section 6: what was typed, and the rate of the day. --}}
                                    @if($purchase->owedIn() && $payment->foreign_amount !== null)
                                        <span class="small text-secondary">
                                            <span class="money">{{ $purchase->inItsCurrency($payment->foreign_amount) }}</span> · {{ __('at :rate', ['rate' => number_format((int) $payment->exchange_rate)]) }}
                                        </span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                {{-- ⚠️ A return settles against the party's BALANCE, not against
                     this document, so Due drops without any payment appearing
                     above it. Said here, or the card reads as an error. --}}
                @php($returned = $purchase->creditedByReturns())

                @if($returned > 0)
                    <div class="card-footer d-flex justify-content-between text-secondary small border-bottom-0">
                        <span>{{ __('Taken off by returns') }}</span>
                        <span class="money">−{{ money($returned, false, $lens) }}</span>
                    </div>
                @endif

                {{-- ⚠️ Section 6, Soran, 2026-11-02: a dollar purchase is owed in
                     dollars. Its dinars are only known on the day it is paid, so
                     the remainder is said in dollars, with today's dinars beside
                     it as an estimate; and what the rate cost on the payments
                     so far is said here as well as on the profit report. --}}
                @if($owedIn = $purchase->owedIn())
                    @php($rateCost = $purchase->rateDifference())
                    @if($rateCost !== 0)
                        <div class="card-footer d-flex justify-content-between small border-bottom-0 {{ $rateCost > 0 ? 'text-danger' : 'text-success' }}">
                            <span>{{ __('Dollar rate difference') }}</span>
                            <span class="money">{{ $rateCost > 0 ? '−' : '+' }}{{ money(abs($rateCost), false, $lens) }}</span>
                        </div>
                    @endif
                    <div class="card-footer d-flex justify-content-between fw-semibold {{ $purchase->dueAtTodaysRate() ? 'border-bottom-0' : '' }}">
                        <span>{{ __('Due') }}</span>
                        <span class="money">{{ $purchase->inItsCurrency((int) $purchase->foreignDue()) }}</span>
                    </div>
                    @if($estimate = $purchase->dueAtTodaysRate())
                        <div class="card-footer d-flex justify-content-between small text-secondary pt-0">
                            <span>{{ __('At today\'s rate, an estimate') }}</span>
                            <span class="money" dir="ltr">≈ {{ money($estimate, in: $lens) }}</span>
                        </div>
                    @endif
                @else
                    <div class="card-footer d-flex justify-content-between fw-semibold">
                        <span>{{ __('Due') }}</span>
                        <span class="money">{{ money($purchase->amountDue(), in: $lens) }}</span>
                    </div>
                @endif
            </div>

            @if($purchase->returns->isNotEmpty())
                <div class="card">
                    <div class="card-header">{{ __('Returns') }}</div>
                    <ul class="list-group list-group-flush">
                        @foreach($purchase->returns as $return)
                            <li class="list-group-item d-flex justify-content-between">
                                @can('purchase_returns.view')
                                    <a href="{{ route('purchase-returns.show', $return) }}" class="text-decoration-none" dir="ltr">
                                        {{ $return->document_no }}
                                    </a>
                                @else
                                    <span dir="ltr">{{ $return->document_no }}</span>
                                @endcan
                                <span class="money">{{ money($return->total_amount, false, $lens) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </div>
<x-record-history :for="$purchase" />
@endsection
