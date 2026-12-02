<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One payment over several invoices — PROJECT_DOC Section 9, Soran, 2026-12-02:
 * *"when customer want pay 25000 to decrease on his acc i cant directly -25,000
 * to acc because this 34,000 not all on one invoice"*.
 *
 * The receipt is a number, not a table: the payments it made all carry it, and
 * the receipt is read from them live. Not unique — that is the point of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('receipt_no', 20)->nullable()->after('document_no');
            $table->index('receipt_no');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['receipt_no']);
            $table->dropColumn('receipt_no');
        });
    }
};
