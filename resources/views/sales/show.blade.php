@extends('layouts.app')

@section('title', $sale->document_no)
@section('steps')<x-document-steps :document="$sale" />@endsection
@section('subheading')
    {{ $sale->sale_date->format(setting('date_format', 'Y-m-d')) }} · {{ $sale->soldTo() }}
@endsection

@section('actions')

    {{-- Section 9b, Soran, 2026-12-19: on the shop's paper, and the other one
         beside it for this sale only. Nothing is stored on the sale. --}}
    <div class="btn-group">
        <a href="{{ route('sales.print', $sale) }}" class="btn btn-outline-secondary" target="_blank" id="print-sale">
            <i class="bi bi-printer me-1"></i>{{ __('Print') }}
        </a>
        <button type="button" class="btn btn-outline-secondary dropdown-toggle dropdown-toggle-split"
                data-bs-toggle="dropdown" aria-expanded="false" aria-label="{{ __('Print on other paper') }}"></button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li>
                <a class="dropdown-item" target="_blank" id="print-sale-other"
                   href="{{ route('sales.print', ['sale' => $sale, 'paper' => App\Support\ReceiptPaper::other()]) }}">
                    {{ __('Print on :paper', ['paper' => App\Support\ReceiptPaper::name(App\Support\ReceiptPaper::other())]) }}
                </a>
            </li>
        </ul>
    </div>

    @can('payments.create')
        <a href="{{ route('payments.create', ['payable_type' => 'sale', 'payable_id' => $sale->id]) }}"
           class="btn btn-outline-primary">
            <i class="bi bi-cash-coin me-1"></i>{{ __('Record payment') }}
        </a>
    @endcan

    @can('sale_returns.create')
        {{-- Section 7: make RETURN the obvious action on the sale page; keep
             edit tucked away. Returns are never blocked by the edit lock. --}}
        @if($sale->status !== 'returned')
            <a href="{{ route('sale-returns.create', $sale) }}" class="btn btn-primary">
                <i class="bi bi-arrow-return-left me-1"></i>{{ __('Return items') }}
            </a>
        @endif
    @endcan

    {{-- Section 9b: edit and delete are always shown — disabled with the lock
         reason as a tooltip — so it never looks as though they do not exist. --}}
    <x-record-actions
        :state="$lockState"
        :edit="route('sales.edit', $sale)"
        :delete="route('sales.destroy', $sale)"
        :delete-label="__('Delete this sale? Its stock goes back into the batches it came from.')" />
@endsection

@section('back')
    <x-back-link :to="route('sales.index')" :label="__('Sales history')" remember="sales" permission="sales.view" />
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    {{-- Section 9b: header, lines, totals, payments, timeline, actions. --}}
    <x-lock-banner :state="$lockState" />

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>{{ __('Items') }}</span>
                    <x-status-badge :status="$sale->status" />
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
                        @foreach($sale->items as $item)
                            <tr>
                                <td>
                                    <a href="{{ route('products.show', $item->product) }}" class="text-decoration-none">
                                        {{ $item->product->name }}
                                    </a>
                                    <div class="small text-secondary app-code">{{ $item->product->sku }}</div>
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
                        <tr class="fw-semibold">
                            <td colspan="4" class="text-end">{{ __('Total') }}</td>
                            <td class="money">{{ money($sale->total_amount, false, $lens) }}</td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            {{--
                What this invoice earned — Soran, 2026-09-27.

                ⚠️ **Revenue here is the invoice less anything returned against
                it**, and cost is the FIFO cost its movements recorded less the
                cost a return put back. The same `DocumentProfit` the list and
                the sales report read, asked for one id — so the figure on this
                document and the figure on the row it came from cannot drift.

                ⚠️ **This is the cohort clock**: everything returned against
                this invoice comes off it, whenever it was returned. The reports
                page answers the other question — what happened between two
                dates — so on a single day the two can differ and both be right.
                The note says which one this is.
            --}}
            @if($profit !== null)
                <div class="card mb-3">
                    <div class="card-header">{{ __('What this invoice earned') }}</div>
                    <div class="card-body">
                        @if($seesCost)
                            <div class="d-flex justify-content-between">
                                <span class="text-secondary">{{ __('Revenue') }}</span>
                                <span class="money">{{ money($profit['revenue'], false, $lens) }}</span>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-secondary">{{ __('What it cost') }}</span>
                                <span class="money">−{{ money($profit['cost'], false, $lens) }}</span>
                            </div>

                            <hr>

                            <div class="d-flex justify-content-between fw-semibold">
                                <span>{{ $profit['profit'] < 0 ? __('Lost on it') : __('Profit') }}</span>
                                <span class="money">{{ money(abs($profit['profit']), false, $lens) }}</span>
                            </div>

                            <div class="small text-secondary mt-2">
                                {{ __('FIFO cost of the units that actually left, less anything returned against this invoice since.') }}
                            </div>
                        @else
                            <div class="text-secondary">
                                {{ hidden_money() }}
                                <div class="small mt-1">{{ __('needs permission to see what things cost') }}</div>
                            </div>
                        @endif
                    </div>
                </div>
            @endif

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
                                    </span>
                                </span>
                                <span class="money {{ $payment->direction === 'in' ? 'text-success' : 'text-danger' }}">
                                    {{ $payment->direction === 'in' ? '+' : '−' }}{{ money($payment->amount, false, $lens) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
                {{-- ⚠️ A return settles against the party's BALANCE, not against
                     this document, so Due drops without any payment appearing
                     above it. Said here, or the card reads as an error. --}}
                @php($returned = $sale->creditedByReturns())

                @if($returned > 0)
                    <div class="card-footer d-flex justify-content-between text-secondary small border-bottom-0">
                        <span>{{ __('Taken off by returns') }}</span>
                        <span class="money">−{{ money($returned, false, $lens) }}</span>
                    </div>
                @endif

                <div class="card-footer d-flex justify-content-between fw-semibold">
                    <span>{{ __('Due') }}</span>
                    <span class="money">{{ money($sale->amountDue(), in: $lens) }}</span>
                </div>
            </div>

            @if($sale->returns->isNotEmpty())
                <div class="card">
                    <div class="card-header">{{ __('Returns') }}</div>
                    <ul class="list-group list-group-flush">
                        @foreach($sale->returns as $return)
                            <li class="list-group-item d-flex justify-content-between">
                                @can('sale_returns.view')
                                    <a href="{{ route('sale-returns.show', $return) }}" class="text-decoration-none" dir="ltr">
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
<x-record-history :for="$sale" />
@endsection
