{{--
    What each document still owes — Section 9, Soran, 2026-12-02: "i want have
    this invoices are have remaining balance as another table like Statement".

    On a customer's page their invoices, on a supplier's their purchases, oldest
    first. Each figure is the document's own amountDue() (ReceiptService::open),
    so this table and the document's own page can never disagree.

    @param  Collection  $open             ReceiptService::open()
    @param  int         $notOnADocument   the part of the balance no document holds
    @param  bool        $customer         whose page this is
    @param  string|null $payUrl           the one-payment-over-several form, when allowed
    @param  int         $held             what a supplier is holding for the shop (Section 7)
    @param  Currency|null $lens
--}}
@php($held ??= 0)
@if($open->isNotEmpty() || $notOnADocument !== 0 || $held > 0)
    <div class="card mb-3" id="still-owed">
        <div class="card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
            <span>{{ $customer ? __('Invoices still owed') : __('Purchases still owed') }}</span>
            @if($payUrl)
                <a href="{{ $payUrl }}" class="btn btn-sm btn-primary" id="receive-payment">
                    <i class="bi bi-cash-coin me-1"></i>{{ $customer ? __('Receive a payment') : __('Pay the supplier') }}
                </a>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                <tr>
                    <th>{{ __('Date') }}</th>
                    <th>{{ $customer ? __('Invoice') : __('Purchase') }}</th>
                    <th class="money">{{ __('Total') }}</th>
                    <th class="money">{{ __('Paid') }}</th>
                    <th class="money">{{ __('Returned') }}</th>
                    <th class="money">{{ __('Still owed') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($open as $line)
                    <tr data-still-owed="{{ $line->document->document_no }}">
                        <td class="small"><span class="app-code">{{ $line->date->format(setting('date_format', 'Y-m-d')) }}</span></td>
                        <td><x-document-link :document="$line->document" :kind="false" /></td>
                        <td class="money">{{ money($line->total, false, $lens) }}</td>
                        <td class="money">{{ $line->paid !== 0 ? money($line->paid, false, $lens) : '—' }}</td>
                        <td class="money">{{ $line->returned !== 0 ? money($line->returned, false, $lens) : '—' }}</td>
                        <td class="money fw-semibold" data-due>
                            {{ money($line->due, false, $lens) }}
                            {{-- Section 6: owed in dollars, paid in dollars on
                                 its own page — never part of a split. --}}
                            @if($line->foreign)
                                <div class="small fw-normal text-secondary">
                                    <span class="money">{{ $line->foreign }}</span> · {{ __('paid on its own page') }}
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach

                {{-- Shown, not hidden — as on the aged-debt report. Nothing
                     writes an opening balance today, so this means the ledger
                     and the documents disagree. --}}
                @if($notOnADocument !== 0)
                    <tr class="text-secondary" data-not-on-a-document>
                        <td colspan="5">
                            {{ $customer ? __('Not on any invoice') : __('Not on any purchase') }}
                            <div class="small">{{ __('Part of the balance that no document holds. Check the whole shop, in Settings, to see why.') }}</div>
                        </td>
                        <td class="money">{{ money($notOnADocument, false, $lens) }}</td>
                    </tr>
                @endif

                {{-- Section 7, *Money the supplier keeps*: theirs to hold,
                     yours to use on a purchase by hand, or to take back. --}}
                @if($held > 0)
                    <tr class="text-success" data-held>
                        <td colspan="5">
                            {{ __('Held by the supplier for you') }}
                            <div class="small">{{ __('Use it on a purchase from that purchase\'s payment screen, or take it back.') }}</div>
                        </td>
                        <td class="money">−{{ money($held, false, $lens) }}</td>
                    </tr>
                @endif
                </tbody>
                <tfoot>
                <tr class="fw-semibold">
                    <td colspan="5">{{ __('Total') }}</td>
                    <td class="money">{{ money((int) $open->sum('due') + $notOnADocument - $held, false, $lens) }}</td>
                </tr>
                </tfoot>
            </table>
        </div>
    </div>
@endif
