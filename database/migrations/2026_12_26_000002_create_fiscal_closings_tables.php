<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المرحلة 5 (الأقفالات): جدول الأقفالات + لقطة أرصدة الحسابات عند الإقفال.
 * قابلة للتراجع بالكامل عبر down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('fiscal_closings')) {
            Schema::create('fiscal_closings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('type', 10);                 // day | week | month | year
                $table->date('period_start');
                $table->date('period_end');
                $table->string('status', 12)->default('closed'); // closed | reopened
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('reopened_by')->nullable();
                $table->timestamp('reopened_at')->nullable();
                $table->unsignedBigInteger('carry_entry_id')->nullable();   // قيد الإقفال السنوي (أرباح/خسائر → الأرباح المحتجزة)
                $table->unsignedBigInteger('opening_entry_id')->nullable(); // قيد افتتاحي للفترة التالية
                $table->text('notes')->nullable();
                $table->text('reopen_notes')->nullable();
                $table->timestamps();

                $table->index(['status', 'period_start', 'period_end'], 'idx_fc_status_period');
                $table->index('type', 'idx_fc_type');
            });
        }

        if (!Schema::hasTable('fiscal_closing_accounts')) {
            Schema::create('fiscal_closing_accounts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('closing_id');
                $table->unsignedBigInteger('account_id');

                // حركة الفترة
                $table->decimal('period_debit', 18, 2)->default(0);
                $table->decimal('period_credit', 18, 2)->default(0);
                // تراكمي حتى نهاية الفترة (يشمل ما قبل الفترة + حركتها)
                $table->decimal('total_debit', 18, 2)->default(0);
                $table->decimal('total_credit', 18, 2)->default(0);
                // صافي الرصيد الختامي (موجب مدين / سالب دائن)
                $table->decimal('closing_balance', 18, 2)->default(0);

                $table->timestamps();

                $table->unique(['closing_id', 'account_id'], 'uniq_fca_closing_account');
                $table->index('account_id', 'idx_fca_account');

                $table->foreign('closing_id')
                    ->references('id')->on('fiscal_closings')
                    ->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_closing_accounts');
        Schema::dropIfExists('fiscal_closings');
    }
};
