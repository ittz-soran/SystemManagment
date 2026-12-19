{{--
    A sale's receipt on an 80mm roll — PROJECT_DOC Section 9b, Soran,
    2026-12-19: the shop says which paper it prints on, and a sale can print on
    the other one for itself only.

    The A4 invoice's content in a column 72mm wide (layouts.roll says why 72):
    the shop, the number as a barcode, the customer, the lines, what was paid
    and what is left, the total in words, and the footer.
--}}
@extends('layouts.roll')

@section('title', $sale->document_no)

@section('content')
    {{-- ⚠️ The amounts on the outer edge, in both directions. The layout's
         `.num` turns the whole cell left-to-right, so `end` meant the right
         and in Kurdish the line amounts sat a column in from the totals under
         them. Here the cell keeps the page's direction and only the figure
         inside it is turned. --}}
    <style>
        .edge { text-align: end; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .edge bdi { direction: ltr; unicode-bidi: isolate; }
    </style>

    @if(shop_logo())
        {{-- Logos must not mirror in RTL. --}}
        <div class="center"><img src="{{ shop_logo() }}" alt="" style="max-height: 14mm; max-width: 50mm"></div>
    @endif

    <h1>{{ setting('shop_name', config('app.name')) }}</h1>

    @if(setting('shop_phone') || setting('shop_phone_2'))
        <div class="center small muted" dir="ltr">
            {{ collect([setting('shop_phone'), setting('shop_phone_2')])->filter()->implode(' · ') }}
        </div>
    @endif
    @if(setting('shop_address'))
        <div class="center small muted">{{ setting('shop_address') }}</div>
    @endif

    <hr>

    {{-- The invoice number as bars, so a scanner at the counter finds the sale
         again when it comes back for a return. Nothing else is in them. --}}
    <div class="barcode">{!! $barcode !!}</div>
    <div class="center big" dir="ltr" data-receipt-number>{{ $sale->document_no }}</div>
    <div class="center small muted" dir="ltr">
        {{ $sale->sale_date->format(setting('date_format', 'Y-m-d')) }}
    </div>

    <hr>

    <div class="row"><span class="muted">{{ __('Customer') }}</span>
        <span>{{ $sale->soldTo() }}</span></div>
    @if($sale->customer->phone)
        <div class="row"><span class="muted">{{ __('Customer phone') }}</span>
            <span dir="ltr">{{ $sale->customer->phone }}</span></div>
    @endif

    <hr>

    {{-- ⚠️ ONE currency on a receipt — Soran, 2026-09-19: "if system on dinar
         all receipts show on dinar and same for other currencies". At the
         rate on the sale itself, never today's: Sale::asWritten. --}}
    @php($writtenIn = $sale->writtenIn())
    @php($say = fn (int $base, bool $mark = true) => $writtenIn
        ? $sale->asWritten($base).($mark ? ' '.$writtenIn->mark() : '')
        : money($base, $mark))

    <table>
        <thead>
        <tr>
            <th class="small muted">{{ __('Product') }}</th>
            <th class="small muted edge">{{ __('Total') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach($sale->items as $item)
            <tr data-receipt-line>
                <td>
                    {{ $item->product->name }}
                    <div class="small muted">
                        <span dir="ltr">{{ qty($item->quantity, $item->product->unit) }} × {{ $say($item->unit_price, false) }}</span>
                    </div>
                </td>
                <td class="edge"><bdi>{{ $say($item->lineTotal(), false) }}</bdi></td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <hr>

    <div class="row big">
        <span>{{ __('Total') }}</span>
        <span class="num" data-receipt-total>{{ $say($sale->total_amount) }}</span>
    </div>
    @if($sale->amountPaid() > 0)
        <div class="row">
            <span>{{ __('Paid') }}</span>
            <span class="num">{{ $say($sale->amountPaid(), false) }}</span>
        </div>
    @endif
    @if($sale->amountDue() > 0)
        <div class="row big">
            <span>{{ __('Remaining') }}</span>
            <span class="num" data-receipt-due>{{ $say($sale->amountDue(), false) }}</span>
        </div>
    @endif

    {{-- The total written out, as on the A4: a digit can be changed with a pen
         and a sentence cannot. --}}
    <div class="small" style="margin-top: 1.5mm">{{ App\Support\AmountInWords::for($sale->total_amount) }}</div>

    <hr>

    <div class="center small muted">{{ __('Served by :name', ['name' => $sale->user->name]) }}</div>

    @if(setting('invoice_footer'))
        <div class="center small" style="margin-top: 1.5mm">{{ setting('invoice_footer') }}</div>
    @endif
@endsection
