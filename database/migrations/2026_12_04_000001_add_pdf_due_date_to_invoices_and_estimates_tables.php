<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->date('pdf_due_date')->nullable()->after('pdf_due_days');
        });

        Schema::table('estimates', function (Blueprint $table) {
            $table->date('pdf_due_date')->nullable()->after('pdf_due_days');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('pdf_due_date');
        });

        Schema::table('estimates', function (Blueprint $table) {
            $table->dropColumn('pdf_due_date');
        });
    }
};
