<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coop_balance_logs', function (Blueprint $table) {
            $table->string('payment_method', 30)->nullable()->after('type');
        });

        DB::table('coop_balance_logs')
            ->where('type', 'topup')
            ->whereNull('payment_method')
            ->update(['payment_method' => 'cash']);

        Schema::create('coop_expenses', function (Blueprint $table) {
            $table->id();
            $table->date('expense_date')->index();
            $table->string('category', 100);
            $table->string('description', 255);
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 30)->default('cash'); // cash | transfer
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('coop_cashier_closings', function (Blueprint $table) {
            $table->id();
            $table->date('closing_date')->unique();
            $table->decimal('opening_balance', 12, 2)->default(0);
            $table->decimal('expected_cash', 12, 2)->default(0);
            $table->decimal('actual_cash', 12, 2)->default(0);
            $table->decimal('difference', 12, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coop_cashier_closings');
        Schema::dropIfExists('coop_expenses');

        Schema::table('coop_balance_logs', function (Blueprint $table) {
            $table->dropColumn('payment_method');
        });
    }
};
