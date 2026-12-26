<?php

namespace App\Reports\Accounting;

use App\Reports\Contracts\Report;

/**
 * كشف الحساب — حساب واحد فقط.
 *
 * يعيد استخدام منطق AccountStatementReport نفسه (نفس الاستعلامات
 * ونفس الرصيد التراكمي) مع فلتر حساب مفرد وفترة زمنية.
 */
class SingleAccountStatementReport implements Report
{
    public function __construct(private AccountStatementReport $base)
    {
    }

    public function key(): string
    {
        return 'single-account-statement';
    }

    public function title(): string
    {
        return 'كشف الحساب';
    }

    public function description(): string
    {
        return 'حركة حساب واحد مع المدين والدائن والرصيد التراكمي وفترة زمنية';
    }

    public function icon(): string
    {
        return 'receipt-cutoff';
    }

    public function category(): string
    {
        return 'accounting';
    }

    public function filters(): array
    {
        return [
            [
                'key'    => 'account_id',
                'required' => true,
                'label'  => 'الحساب',
                'type'   => 'account',
                'source' => 'accounts',
                'col'    => 'col-md-6',
            ],
            [
                'key'   => 'date_from',
                'required' => true,
                'label' => 'من تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'   => 'date_to',
                'required' => true,
                'label' => 'إلى تاريخ',
                'type'  => 'date',
                'col'   => 'col-md-3',
            ],
            [
                'key'    => 'currency_id',
                'label'  => 'العملة',
                'type'   => 'select',
                'source' => 'coins',
                'col'    => 'col-md-3',
            ],
            [
                'key'    => 'report_currency',
                'label'  => 'العملة الموحدة',
                'type'   => 'select',
                'source' => 'coins',
                'placeholder' => 'عملة كل مستند',
                'col'    => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return $this->base->columns();
    }

    public function run(array $filters): array
    {
        // الحساب المفرد يمر عبر مسار account_id القديم في التقرير الأساسي.
        unset($filters['account_parent'], $filters['account_from'], $filters['account_to']);

        return $this->base->run($filters);
    }
}
