@extends('layouts.app')

@section('title', __('Payments'))

@section('actions')
@endsection

@section('content')
    <x-archived-notice :count="$archivedCount" />

    <x-lens-note :lens="$lens" />

    {{-- Section 4: reports read the direction, so cash in and cash out stay
         separate and legible. --}}
    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-secondary small">{{ __('Money in') }}</div>
                    <div class="fs-4 fw-semibold money text-success">{{ money($totalIn, in: $lens) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-secondary small">{{ __('Money out') }}</div>
                    <div class="fs-4 fw-semibold money text-danger">{{ money($totalOut, in: $lens) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-secondary small">{{ __('Net') }}</div>
                    <div class="fs-4 fw-semibold money">{{ money($totalIn - $totalOut, in: $lens) }}</div>
                </div>
            </div>
        </div>
    </div>

    <form method="GET" class="card card-body mb-3">
        <div class="row g-2 align-items-end">
            <div class="col-md-2">
                <label for="search" class="form-label small">{{ __('Document') }}</label>
                <input id="search" type="search" name="search" value="{{ request('search') }}"
                       class="form-control form-control-sm" placeholder="PAY-">
            </div>
            <div class="col-md-2">
                <label for="direction" class="form-label small">{{ __('Direction') }}</label>
                <select id="direction" name="direction" class="form-select form-select-sm">
                    <option value="">{{ __('All') }}</option>
                    <option value="in" @selected(request('direction') === 'in')>{{ __('In') }}</option>
                    <option value="out" @selected(request('direction') === 'out')>{{ __('Out') }}</option>
                </select>
            </div>
            <div class="col-md-2">
                <label for="method" class="form-label small">{{ __('Method') }}</label>
                <select id="method" name="method" class="form-select form-select-sm">
                    <option value="">{{ __('All') }}</option>
                    @foreach([...App\Models\Payment::MONEY_METHODS, App\Models\Payment::METHOD_CREDIT] as $value)
                        <option value="{{ $value }}" @selected(request('method') === $value)>{{ App\Models\Payment::methodName($value) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label for="from" class="form-label small">{{ __('From') }}</label>
                <input id="from" type="date" name="from" value="{{ request('from') }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2">
                <label for="to" class="form-label small">{{ __('To') }}</label>
                <input id="to" type="date" name="to" value="{{ request('to') }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button class="btn btn-sm btn-outline-primary">{{ __('Filter') }}</button>
                <a href="{{ route('payments.index') }}" class="btn btn-sm btn-outline-secondary">{{ __('Clear') }}</a>
            </div>
            <div class="col-12">
                <x-date-presets />
            </div>
        </div>
    </form>

    @if($payments->isEmpty())
        <div class="card">
            <x-empty-state icon="cash-coin" :message="__('No payments recorded yet.')" />
        </div>
    @else
        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 table-cards">
                    <thead>
                    <tr>
                        <th>{{ __('Document') }}</th>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Against') }}</th>
                        <th>{{ __('Method') }}</th>
                        <th>{{ __('By') }}</th>
                        <th class="money">{{ __('Amount') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($payments as $payment)
                        <tr>
                            <td class="list-card-title fw-medium">
                                <x-document-link :document="$payment" :kind="false" />
                                {{-- One of several taken at once — Section 9, 2026-12-02. --}}
                                @if($payment->receipt_no)
                                    <a href="{{ route('receipts.show', $payment->receipt_no) }}" class="badge text-bg-light text-decoration-none app-code ms-1">{{ $payment->receipt_no }}</a>
                                @endif
                            </td>
                            <td data-label="{{ __('Date') }}"><span class="app-code">{{ $payment->paid_at->format(setting('date_format', 'Y-m-d')) }}</span></td>
                            <td class="small" data-label="{{ __('Against') }}">
                                <x-document-link :document="$payment->payable"
                                                 :type="$payment->payable_type"
                                                 :id="$payment->payable_id" />
                            </td>
                            <td data-label="{{ __('Method') }}">{{ App\Models\Payment::methodName($payment->payment_method) }}</td>
                            <td class="small text-secondary" data-label="{{ __('By') }}">{{ $payment->user->name }}</td>
                            <td class="money fw-semibold {{ $payment->direction === 'in' ? 'text-success' : 'text-danger' }}" data-label="{{ __('Amount') }}">
                                {{ $payment->direction === 'in' ? '+' : '−' }}{{ money($payment->amount, in: $lens) }}
                            </td>
                            <td class="list-card-actions text-end">
                                <x-row-actions
                                    :edit="Gate::allows('payments.edit') ? route('payments.edit', $payment) : null"
                                    :delete="Gate::allows('payments.delete') ? route('payments.destroy', $payment) : null"
                                    :delete-label="__('Delete :document? :amount goes back onto what is owed.', [
                                        'document' => $payment->document_no,
                                        'amount' => money($payment->amount, in: $lens),
                                    ])" />
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $payments->links() }}</div>
    @endif
@endsection
