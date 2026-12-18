<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three enums learn the words that money a supplier keeps needs — Section 7,
 * *Money the supplier keeps*, Soran, 2026-12-18.
 *
 * - `payments.payable_type` → `supplier`: a payment on account, the part of a
 *   payment the supplier kept, or money they hand back later. It belongs to no
 *   purchase, so it hangs off the supplier.
 * - `payments.payment_method` → `credit`: a purchase paid out of what the
 *   supplier already holds. No money moves, so it is never cash.
 * - `account_transactions.type` → `credit`: the part of a return the supplier
 *   keeps. Its own word so that it is never read as a credit to the purchase.
 *
 * ⚠️ MariaDB refuses any word an enum does not list (*data truncated*), and
 * SQLite here takes any — which is exactly how a missing word reaches a shop.
 *
 * ⚠️ **And two columns could not hold a supplier below zero at all.**
 * `suppliers.balance` and `account_transactions.balance_after` were created
 * UNSIGNED, the floor written into the schema. MariaDB answered the first
 * payment a supplier kept with *1264 Out of range value for column
 * 'balance_after'*; SQLite has no unsigned types and said nothing. Both become
 * signed. `customers.balance` stays unsigned: a customer still never goes
 * below zero (Section 7, Refunds), and the column says so too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->enum('payable_type', ['sale', 'purchase', 'sale_return', 'purchase_return', 'supplier'])->change();
            $table->enum('payment_method', ['cash', 'bank', 'transfer', 'credit'])->default('cash')->change();
        });

        Schema::table('account_transactions', function (Blueprint $table) {
            $table->enum('type', [
                'sale', 'purchase', 'payment', 'refund', 'return', 'opening_balance', 'credit',
            ])->change();
            $table->bigInteger('balance_after')->change();
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->bigInteger('balance')->default(0)->change();
        });
    }

    /**
     * Narrowing back would fail on any row that uses the new words or a
     * supplier below zero, and a failed rollback half-way through is worse
     * than one that leaves wider columns behind. They are harmless unused.
     */
    public function down(): void
    {
        //
    }
};
