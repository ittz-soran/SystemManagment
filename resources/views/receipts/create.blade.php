@extends('layouts.app')

{{--
    One payment over several documents — Section 9, Soran, 2026-12-02: "when
    customer want pay 25000 to decrease on his acc i cant directly -25,000 to acc
    because this 34,000 not all on one invoice".

    The amount fills the boxes oldest first, as it is typed (ReceiptService::
    split is the same rule); any box can then be changed. The boxes are in the
    reader's own currency and must add up to the amount as typed — the
    controller checks the same thing, in the same units.
--}}

@php
    use App\Support\Money;

    $name = $customer ? $party->displayName() : $party->name;
    $currency = $lens ?? Money::base();
    $converts = $currency->code !== Money::base()->code;
    // A figure in the box's own minor units — what the script adds up.
    $inBox = fn (int $base): int => $converts ? Money::fromBase($base, $currency) : $base;

    $words = [
        'more' => __('That is more than is owed on these documents: :owed.'),
        'adds' => __('The documents add up to :sum, not :amount.'),
        'over' => __('A line is more than its document owes.'),
    ];
@endphp

@section('title', $customer ? __('Receive a payment') : __('Pay the supplier'))
@section('subheading', $name)

@section('back')
    <x-back-link :to="$backUrl" :label="$name" />
@endsection

@section('actions')
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    <form action="{{ $action }}" method="POST" data-guard-submit id="receipt-form"
          data-decimals="{{ $currency->decimals }}" data-mark="{{ $currency->mark() }}">
        @csrf

        <div class="row g-3">
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-body">
                        <div class="mb-3">
                            <label for="amount" class="form-label">
                                {{ $customer ? __('Amount received') : __('Amount paid') }}
                            </label>
                            <x-money-input name="amount" :lens="$lens" :min="1" required autofocus
                                           :data-numpad="__('Amount')" />
                            <div class="form-text">
                                {{ __('It goes on the oldest first. Change any line in the table before saving.') }}
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="payment_method" class="form-label">{{ __('Method') }}</label>
                            <select id="payment_method" name="payment_method" class="form-select">
                                @foreach(['cash' => __('Cash'), 'bank' => __('Bank'), 'transfer' => __('Transfer')] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('payment_method', 'cash') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="paid_at" class="form-label">{{ __('Date') }}</label>
                            <input id="paid_at" type="date" name="paid_at" class="form-control" required
                                   value="{{ old('paid_at', today()->toDateString()) }}">
                        </div>

                        <div class="mb-3">
                            <label for="notes" class="form-label">{{ __('Notes') }}</label>
                            <input id="notes" name="notes" class="form-control" maxlength="255" value="{{ old('notes') }}">
                        </div>

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary" id="receipt-save"
                                    data-submitting-text="{{ __('Saving…') }}">{{ __('Save payment') }}</button>
                            <a href="{{ $backUrl }}" class="btn btn-outline-secondary">{{ __('Cancel') }}</a>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header">{{ $customer ? __('Invoices still owed') : __('Purchases still owed') }}</div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                            <tr>
                                <th>{{ __('Date') }}</th>
                                <th>{{ $customer ? __('Invoice') : __('Purchase') }}</th>
                                <th class="money">{{ __('Still owed') }}</th>
                                <th class="money" style="min-width: 9rem">{{ __('This payment') }}</th>
                                <th class="money">{{ __('Left after') }}</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($open as $line)
                                <tr data-receipt-line="{{ $line->document->document_no }}">
                                    <td class="small"><span class="app-code">{{ $line->date->format(setting('date_format', 'Y-m-d')) }}</span></td>
                                    <td><x-document-link :document="$line->document" :kind="false" /></td>
                                    <td class="money">{{ money($line->due, false, $lens) }}</td>
                                    @if($line->takes)
                                        <td>
                                            <input type="number" name="shares[{{ $line->document->id }}]"
                                                   class="form-control form-control-sm text-end" dir="ltr"
                                                   min="0" step="{{ Money::step($lens) }}" inputmode="decimal"
                                                   aria-label="{{ __('This payment on :document', ['document' => $line->document->document_no]) }}"
                                                   data-share data-due="{{ $inBox($line->due) }}"
                                                   value="{{ old('shares.'.$line->document->id) }}">
                                        </td>
                                        <td class="money text-secondary" data-left>{{ money($line->due, false, $lens) }}</td>
                                    @else
                                        {{-- Section 6: owed in dollars, paid in dollars, on its own page. --}}
                                        <td colspan="2" class="small text-secondary">
                                            <span class="money">{{ $line->foreign }}</span> · {{ __('paid on its own page') }}
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                            </tbody>
                            <tfoot>
                            <tr class="fw-semibold">
                                <td colspan="3">{{ __('On the documents') }}</td>
                                <td class="money" id="receipt-put-on">0</td>
                                <td></td>
                            </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div class="card-body pt-2 pb-2 small text-danger d-none" id="receipt-problem" role="alert"></div>
                    @if($notOnADocument !== 0)
                        <div class="card-footer small text-secondary">
                            {{ __(':amount of the balance is on no document, so it cannot be paid from here.', ['amount' => money($notOnADocument, in: $lens)]) }}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </form>
@endsection

@push('scripts')
    <script type="application/json" id="receipt-words">{!! json_encode($words, JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
    <script>
        (() => {
            const form = document.getElementById('receipt-form');
            const amount = document.getElementById('amount');
            const boxes = [...form.querySelectorAll('[data-share]')];
            const words = JSON.parse(document.getElementById('receipt-words').textContent);
            const places = Number(form.dataset.decimals);
            const mark = form.dataset.mark;
            const per = 10 ** places;
            const problem = document.getElementById('receipt-problem');

            // Figures in the box's minor units, so nothing is added up in floats.
            const minor = (value) => {
                const n = Number(String(value ?? '').replace(/,/g, '').trim() || 0);

                return Number.isFinite(n) ? Math.round(n * per) : NaN;
            };
            const typed = (m) => (m / per).toFixed(places);
            const shown = (m) => `${(m / per).toLocaleString('en-US', { minimumFractionDigits: places, maximumFractionDigits: places })} ${mark}`;
            const owed = boxes.reduce((sum, box) => sum + Number(box.dataset.due), 0);

            /** Oldest first — the rule ReceiptService::split() keeps on the server. */
            function fill() {
                let rest = Math.max(0, minor(amount.value) || 0);

                boxes.forEach((box) => {
                    const take = Math.min(rest, Number(box.dataset.due));
                    box.value = take > 0 ? typed(take) : '';
                    rest -= take;
                });

                check();
            }

            function check() {
                const want = minor(amount.value) || 0;
                let total = 0;
                let over = false;

                boxes.forEach((box) => {
                    const share = minor(box.value) || 0;
                    const due = Number(box.dataset.due);
                    const too = share > due || share < 0;

                    total += share;
                    over ||= too;
                    box.classList.toggle('is-invalid', too);
                    box.closest('tr').querySelector('[data-left]').textContent = shown(Math.max(0, due - share));
                });

                document.getElementById('receipt-put-on').textContent = shown(total);

                const say = want > owed
                    ? words.more.replace(':owed', shown(owed))
                    : over
                        ? words.over
                        : total !== want && want > 0
                            ? words.adds.replace(':sum', shown(total)).replace(':amount', shown(want))
                            : '';

                problem.textContent = say;
                problem.classList.toggle('d-none', say === '');
            }

            amount.addEventListener('input', fill);
            boxes.forEach((box) => box.addEventListener('input', check));

            // Back from a refused save: the boxes as they were sent, not refilled.
            if (amount.value !== '' && boxes.every((box) => box.value === '')) {
                fill();
            } else {
                check();
            }
        })();
    </script>
@endpush
