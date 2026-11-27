<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('invoices', 'payment_url')) {
                $table->text('payment_url')->nullable()->after('payment_method');
            }
            if (!Schema::hasColumn('invoices', 'payment_expired_at')) {
                $table->timestamp('payment_expired_at')->nullable()->after('payment_url');
            }
            if (Schema::hasColumn('invoices', 'snap_token')) {
                $table->dropColumn('snap_token');
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('invoices', 'snap_token')) {
                $table->string('snap_token')->nullable()->after('payment_method');
            }
            $columnsToDrop = [];
            if (Schema::hasColumn('invoices', 'payment_url')) {
                $columnsToDrop[] = 'payment_url';
            }
            if (Schema::hasColumn('invoices', 'payment_expired_at')) {
                $columnsToDrop[] = 'payment_expired_at';
            }
            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
