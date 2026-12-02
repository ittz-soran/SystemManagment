@extends('layouts.app')

@section('title', $customer->displayName())
{{-- Guarded: @section with a NULL second argument is treated as the
     block form and opens an output buffer that never closes. --}}
@if($customer->phone)
    @section('subheading', $customer->phone)
@endif

@section('actions')

    @can('customers.edit')
        @if(! ($customer->is_system ?? false))
            <button type="button" class="btn btn-outline-secondary"
                    data-bs-toggle="modal" data-bs-target="#customer-edit"
                    data-action="{{ route('customers.update', $customer) }}"
                    data-name="{{ $customer->name }}"
                    data-phone="{{ $customer->phone }}"
                    data-address="{{ $customer->address }}"
                    data-type="{{ $customer->type }}">
                <i class="bi bi-pencil me-1"></i>{{ __('Edit') }}
            </button>
        @endif
    @endcan
@endsection

@section('back')
    <x-back-link :to="route('customers.index')" :label="__('Customers')" remember="customers" permission="customers.view" />
@endsection

@section('content')
    <x-lens-note :lens="$lens" />

    {{-- Section 9, 2026-10-20: said once, where it matters — its invoices
         print on A5. --}}
    @if($customer->isGovernment())
        <div class="alert alert-info py-2 small d-flex align-items-center gap-2">
            <i class="bi bi-building"></i>{{ __('Government customer — their sale invoices print on A5.') }}
        </div>
    @endif

    {{-- Section 9: a balance statement, read from the ledger. Section 4:
         account_transactions is the truth; the balance column is a cache. --}}
    <div class="card mb-3">
        <div class="card-body d-flex justify-content-between align-items-center">
            <div class="text-secondary">{{ __('Owes the shop') }}</div>
            <div class="fs-4 fw-semibold money">{{ money($customer->balance, in: $lens) }}</div>
        </div>
    </div>

    @include('partials.still-owed', ['customer' => true])

    <div class="card">
        <div class="card-header">{{ __('Statement') }}</div>
        @if($transactions->isEmpty())
            <x-empty-state icon="journal" :message="__('No transactions yet.')" />
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                    <tr>
                        <th>{{ __('When') }}</th>
                        <th>{{ __('Type') }}</th>
                        <th>{{ __('Reference') }}</th>
                        <th class="money">{{ __('Change') }}</th>
                        <th class="money">{{ __('Balance') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($transactions as $transaction)
                        <tr>
                            <td class="small"><span class="app-code">{{ $transaction->created_at->format('Y-m-d H:i') }}</span></td>
                            <td><span class="badge text-bg-light">{{ Str::headline($transaction->type) }}</span></td>
                            <td class="small">
                                <x-ledger-reference :transaction="$transaction" />
                            </td>
                            <td class="money {{ $transaction->amount > 0 ? 'text-danger' : 'text-success' }}">
                                {{ $transaction->amount > 0 ? '+' : '' }}{{ money($transaction->amount, false, $lens) }}
                            </td>
                            <td class="money fw-semibold">{{ money($transaction->balance_after, false, $lens) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="mt-3">{{ $transactions->links() }}</div>

    @can('customers.edit')
        <x-person-edit-modal kind="customers" id="customer-edit" :types="true"
                             :title="__('Edit customer')"
                             :save="__('Save customer')" />
    @endcan
<x-record-history :for="$customer" />
@endsection
