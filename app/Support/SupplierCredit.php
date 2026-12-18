<?php

namespace App\Support;

use App\Models\Purchase;
use App\Models\Supplier;
use RuntimeException;

/**
 * Money a supplier is holding for the shop — PROJECT_DOC Section 7, *Money the
 * supplier keeps*, Soran, 2026-12-18.
 *
 * **Credit held = what the supplier's purchases still owe − the balance.**
 *
 * Every purchase posts what it owes to the ledger and every payment on it
 * posts what it settled, so in a shop that never used this the two are equal
 * and the credit is 0 — measured on his copy: 35 suppliers of 36 to the dinar.
 * What moves them apart is exactly the money that belongs to no purchase: a
 * payment on account, or the part of a return the supplier kept, take the
 * balance down and leave every purchase as it was. Using the credit on a
 * purchase takes that purchase down and leaves the balance — the money was
 * counted when it left the till.
 *
 * Worked out, never stored: a stored figure would be one more thing that
 * could disagree with the records it summarises.
 *
 * Below zero is money paid that nothing accounts for — the 297,100 the ledger
 * dropped on the floor before suppliers stopped flooring. The health check
 * names it.
 */
final class SupplierCredit
{
    /** What the supplier's live purchases still owe, each by its own amountDue(), negatives included. */
    public static function owedOnPurchases(Supplier $supplier): int
    {
        return array_sum(DocumentDues::dueFor(Purchase::where('supplier_id', $supplier->id)));
    }

    /** What the supplier is holding for the shop, read fresh — the balance may have moved this request. */
    public static function held(Supplier $supplier): int
    {
        $balance = (int) Supplier::withTrashed()->whereKey($supplier->id)->value('balance');

        return self::owedOnPurchases($supplier) - $balance;
    }

    /**
     * After a change, refuse it if it took the credit below zero — or further
     * below, for a supplier already there from before this existed. Run inside
     * the change's transaction, so a refusal rolls it back.
     *
     * The one guard for every way credit is undone: a payment on account
     * deleted or lowered, a return that kept credit deleted, money back that
     * was more than was held.
     */
    public static function refuseIfOverdrawn(Supplier $supplier, int $before): void
    {
        $after = self::held($supplier);

        if ($after < 0 && $after < $before) {
            throw new RuntimeException(__(':supplier is holding only :held of yours, and the rest has already been used on purchases. Remove that first.', [
                'supplier' => $supplier->name,
                'held' => money(max(0, $before)),
            ]));
        }
    }
}
