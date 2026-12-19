<?php

namespace App\Support;

/**
 * Which paper a sale's receipt prints on — PROJECT_DOC Section 9b, *A sale's
 * receipt on an 80mm roll*, Soran, 2026-12-19: *"لە ڕێکخستن دیاری بکرێت
 * کامیان بەردەوام بیکات و لە فرۆشتنیش بتوانیت تەنها بۆ ئەو فرۆشتنە
 * بیگۆڕیت"* — Settings says which one it always prints on, and a sale can
 * change it for that sale only.
 *
 * Only the shop's choice is stored. A sale printed on the other paper says so
 * in the address (`?paper=`), so nothing about it is kept on the sale and a
 * reprint starts at the shop's paper again.
 */
final class ReceiptPaper
{
    public const ROLL = 'roll';

    public const A4 = 'a4';

    public const ALL = [self::ROLL, self::A4];

    /**
     * The shop's paper. A4 when it was never set, so a shop that does nothing
     * prints exactly what it printed before there was a choice.
     */
    public static function shops(): string
    {
        $paper = setting('sale_receipt_paper', self::A4);

        return in_array($paper, self::ALL, true) ? $paper : self::A4;
    }

    /** The paper that is not the shop's — what "for this sale only" offers. */
    public static function other(): string
    {
        return self::shops() === self::ROLL ? self::A4 : self::ROLL;
    }

    /** Whether a saved sale goes straight to its receipt to be printed. Off when it was never set. */
    public static function printsOnSave(): bool
    {
        return setting('print_after_sale') === '1';
    }

    /** The paper in the shop's own words. Literals, so translations:check sees them. */
    public static function name(string $paper): string
    {
        return $paper === self::ROLL ? __('80mm roll') : __('A4');
    }
}
