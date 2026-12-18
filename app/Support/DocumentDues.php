<?php

namespace App\Support;

use App\Models\AccountTransaction;
use App\Models\Payment;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a list of invoices or purchases still owes, asked once for the whole
 * list — PROJECT_DOC Section 8b, "What a list of documents still owes — in
 * bulk", 2026-12-18.
 *
 * `amountDue()` is three queries, and the lists asked it once per row — two of
 * them of every document the shop ever wrote. Six months of trading put Sales
 * history at 11,752 queries and the printed sales report at 27,021. Here the
 * same three figures are two grouped queries, however many documents.
 *
 * ⚠️ **A second way of working out the most delicate figure in the system.**
 * Every term has to mean what the document's own method means:
 *
 * - paid on a SALE is money in less money out — change handed back when a cart
 *   is edited down — summed over the payment's `amount` (Sale::amountPaid);
 * - paid on a PURCHASE is money out less money back, summed over what each
 *   payment SETTLED, which on a dollar purchase is not what left the till
 *   (Purchase::amountPaid, Payment::SETTLED);
 * - what returns took off is the credit the ledger APPLIED for the document's
 *   live returns, never the returns' totals (CreditedByReturns).
 *
 * DocumentDuesTest holds every case that has been wrong before against the
 * document's own figures, one by one.
 */
final class DocumentDues
{
    /** The column each kind keeps its total in. */
    private const TOTAL = [
        Sale::class => 'total_amount',
        Purchase::class => 'grand_total',
    ];

    /**
     * Ask once for every document in the list and remember the answers on
     * them, so amountPaid(), creditedByReturns() and amountDue() read them
     * without going back to the database — eager loading, for a figure.
     *
     * Only for reading a list. A document that is about to be paid, edited or
     * returned is read fresh, under its lock.
     *
     * @param  iterable<Sale|Purchase>  $documents
     */
    public static function load(iterable $documents): void
    {
        foreach (collect($documents)->groupBy(fn ($document) => $document::class) as $class => $group) {
            $figures = self::figures($class, $group->pluck('id')->all());

            foreach ($group as $document) {
                $document->rememberDues(
                    $figures['paid'][$document->id] ?? 0,
                    $figures['credited'][$document->id] ?? 0,
                );
            }
        }
    }

    /**
     * What each document the query matches still owes, without loading them:
     * id => dinars, three queries in all. For counting the ones still owing
     * across a whole filtered list.
     *
     * @param  Builder<Sale>|Builder<Purchase>  $documents
     * @return array<int, int>
     */
    public static function dueFor(Builder $documents): array
    {
        $class = $documents->getModel()::class;
        $ids = (clone $documents)->reorder()->select($documents->getModel()->getQualifiedKeyName());
        $figures = self::figures($class, $ids);

        $due = [];

        foreach ((clone $documents)->reorder()->pluck(self::TOTAL[$class], 'id') as $id => $total) {
            $due[(int) $id] = (int) $total
                - ($figures['paid'][$id] ?? 0)
                - ($figures['credited'][$id] ?? 0);
        }

        return $due;
    }

    /**
     * @param  class-string<Sale|Purchase>  $class
     * @param  array<int, int>|Builder  $ids
     * @return array{paid: array<int, int>, credited: array<int, int>}
     */
    private static function figures(string $class, array|Builder $ids): array
    {
        if (is_array($ids) && $ids === []) {
            return ['paid' => [], 'credited' => []];
        }

        $document = new $class;

        // ⚠️ Signed before it is negated: `amount` is UNSIGNED, and MySQL keeps
        // an unsigned operand's result unsigned — the minus wraps. Same reason
        // as Payment::SETTLED.
        $paid = $document instanceof Purchase
            ? 'SUM(CASE WHEN direction = \'out\' THEN '.Payment::SETTLED.' ELSE -('.Payment::SETTLED.') END)'
            : 'SUM(CASE WHEN direction = \'in\' THEN CAST(amount AS SIGNED) ELSE -CAST(amount AS SIGNED) END)';

        $paidByDocument = Payment::query()
            ->where('payable_type', $document->getMorphClass())
            ->whereIn('payable_id', $ids)
            ->groupBy('payable_id')
            ->selectRaw("payable_id, {$paid} AS paid")
            ->pluck('paid', 'payable_id');

        // The credit the ledger applied for each document's live returns. A
        // deleted return's reversal is another row against it, so they net to
        // nothing either way; leaving the deleted ones out matches the trait.
        $relation = $document->returns();
        $returns = $relation->getRelated()->getTable();
        $parent = $relation->getForeignKeyName();

        $creditedByDocument = AccountTransaction::query()
            ->join($returns, "{$returns}.id", '=', 'account_transactions.reference_id')
            ->where('account_transactions.reference_type', $document->returnsLedgerType())
            // Not the part the supplier kept — the trait leaves it out too.
            ->where('account_transactions.type', '!=', AccountTransaction::TYPE_CREDIT)
            ->whereNull("{$returns}.deleted_at")
            ->whereIn("{$returns}.{$parent}", $ids)
            ->groupBy("{$returns}.{$parent}")
            ->selectRaw("{$returns}.{$parent} AS document_id, -SUM(account_transactions.amount) AS credited")
            ->pluck('credited', 'document_id');

        $ints = fn ($figures) => $figures->mapWithKeys(fn ($value, $id) => [(int) $id => (int) $value])->all();

        return ['paid' => $ints($paidByDocument), 'credited' => $ints($creditedByDocument)];
    }
}
