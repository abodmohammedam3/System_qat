<?php

namespace App\Reports\Vouchers;

use App\Models\Accounting\PaymentVoucher;
use App\Models\Accounting\ReceiptVoucher;
use App\Reports\Contracts\Report;

/**
 * تقرير سندات القبض والصرف.
 *
 * يدمج النوعين في قائمة واحدة زمنياً مع مؤشر النوع،
 * ويعرض الحساب المدين/الدائن ورقم القيد المرتبط (جسر الربط المحاسبي).
 */
class VouchersReport implements Report
{
    private const PER_PAGE = 50;

    public function key(): string
    {
        return 'vouchers';
    }

    public function title(): string
    {
        return 'سندات القبض والصرف';
    }

    public function description(): string
    {
        return 'جميع سندات القبض والصرف مع رقم القيد المرتبط';
    }

    public function icon(): string
    {
        return 'cash-coin';
    }

    public function category(): string
    {
        return 'vouchers';
    }

    public function filters(): array
    {
        return [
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
                'key'    => 'account_id',
                'label'  => 'الحساب',
                'type'   => 'account',
                'mode'   => 'all',
                'source' => 'accounts',
                'col'    => 'col-md-3',
            ],
            [
                'key'    => 'voucher_type',
                'label'  => 'نوع السند',
                'type'   => 'select',
                'source' => 'voucherTypes',
                'col'    => 'col-md-3',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'date',          'label' => 'التاريخ',        'type' => 'date'],
            ['key' => 'voucher_type',  'label' => 'النوع',          'type' => 'text'],
            ['key' => 'voucher_no',    'label' => 'رقم السند',      'type' => 'text'],
            ['key' => 'debit_account', 'label' => 'الحساب المدين',  'type' => 'text'],
            ['key' => 'credit_account','label' => 'الحساب الدائن',  'type' => 'text'],
            ['key' => 'entry_no',      'label' => 'رقم القيد',      'type' => 'text'],
            ['key' => 'currency',      'label' => 'العملة',         'type' => 'text'],
            ['key' => 'local_amount',  'label' => 'المبلغ المحلي',  'type' => 'money', 'footer' => 'sum'],
        ];
    }

    public function run(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $type = (int) ($filters['voucher_type'] ?? 0); // 0 = الكل, 1 = قبض, 2 = صرف
        $accountId = (int) ($filters['account_id'] ?? 0);

        $wants = fn (int $which): bool => $type === 0 || $type === $which;

        // ── استعلاما الأساس: أعمدة عددية فقط (kind/id/date/amount) ──
        // التسميات (أسماء الحسابات، رقم القيد...) تُحمَّل لصفوف الصفحة الحالية فقط.
        // نفس فلاتر التاريخ على الجدولين (كلاهما يحمل العمودين voucherDate و localAmount).
        $parts = [];

        if ($wants(1)) {
            $parts[] = ReceiptVoucher::query()->toBase()
                ->selectRaw('1 as kind')
                ->selectRaw('receiptID as id')
                ->selectRaw('voucherDate as sort_date')
                ->selectRaw('localAmount as amount')
                ->when($accountId > 0, fn ($q) => $q->where(function ($w) use ($accountId) {
                    $w->where('debitAccountID', $accountId)->orWhere('creditAccountID', $accountId);
                }))
                ->when(!empty($filters['date_from']), fn ($q) => $q->where('voucherDate', '>=', $filters['date_from']))
                ->when(!empty($filters['date_to']), fn ($q) => $q->where('voucherDate', '<=', $filters['date_to']));
        }

        if ($wants(2)) {
            $parts[] = PaymentVoucher::query()->toBase()
                ->selectRaw('2 as kind')
                ->selectRaw('paymentID as id')
                ->selectRaw('voucherDate as sort_date')
                ->selectRaw('localAmount as amount')
                ->when($accountId > 0, fn ($q) => $q->where(function ($w) use ($accountId) {
                    $w->where('beneficiaryAccountID', $accountId)->orWhere('paymentAccountID', $accountId);
                }))
                ->when(!empty($filters['date_from']), fn ($q) => $q->where('voucherDate', '>=', $filters['date_from']))
                ->when(!empty($filters['date_to']), fn ($q) => $q->where('voucherDate', '<=', $filters['date_to']));
        }

        // حماية: نوع سند غير معروف (خارج 0/1/2) → لا استعلامات
        if ($parts === []) {
            return [
                'rows'   => [],
                'totals' => ['local_amount' => 0.0],
                'meta'   => [
                    'pagination' => [
                        'current_page' => 1,
                        'last_page'    => 1,
                        'per_page'     => self::PER_PAGE,
                        'total'        => 0,
                    ],
                ],
            ];
        }

        // ── الإجماليات على كل السندات المطابقة (قبل قصّ الصفحة) ──
        // استعلامان تجميعيان (COUNT + SUM) بدل تحميل كل الصفوف في الذاكرة
        $total = 0.0;
        $count = 0;

        foreach ($parts as $part) {
            $agg = (clone $part)
                ->cloneWithout(['columns'])
                ->selectRaw('COUNT(*) as c')
                ->selectRaw('COALESCE(SUM(localAmount), 0) as s')
                ->first();

            $count += (int) ($agg->c ?? 0);
            $total += (float) ($agg->s ?? 0);
        }

        $total = round($total, 2);

        // B1: الطباعة/التصدير (all=true) تتجاوز الترقيم — كل الصفوف حتى حدّ export_max_rows
        $perPage = !empty($filters['_all'])
            ? max(1, min($count, (int) config('reports.export_max_rows', 50000)))
            : self::PER_PAGE;

        $lastPage = max(1, (int) ceil($count / $perPage));
        $page = min($page, $lastPage);

        // ── ترتيب زمني موحّد + pagination على مستوى SQL (UNION ALL + LIMIT) ──
        // نفس منطق الترتيب السابق: التاريخ، ثم القبض قبل الصرف، ثم رقم السند
        if (count($parts) === 2) {
            $parts[0]->unionAll($parts[1]);
        }

        $pageRows = $parts[0]
            ->orderBy('sort_date')
            ->orderBy('kind')
            ->orderBy('id')
            ->limit($perPage)
            ->offset(($page - 1) * $perPage)
            ->get();

        // ── تحميل التسميات لصفوف الصفحة فقط (≤ 50 صفاً) عبر نفس العلاقات السابقة ──
        $receiptIds = [];
        $paymentIds = [];

        foreach ($pageRows as $row) {
            if ((int) $row->kind === 1) {
                $receiptIds[] = (int) $row->id;
            } else {
                $paymentIds[] = (int) $row->id;
            }
        }

        $receiptsById = $receiptIds === [] ? collect()
            : ReceiptVoucher::query()
                ->with([
                    'debitAccount:accountID,accCode,accName',
                    'creditAccount:accountID,accCode,accName',
                    'currency:coinsID,coinsName,coinsCode',
                    'entry:entryID,entryNo',
                ])
                ->whereIn('receiptID', $receiptIds)
                ->get()
                ->keyBy('receiptID');

        $paymentsById = $paymentIds === [] ? collect()
            : PaymentVoucher::query()
                ->with([
                    'beneficiaryAccount:accountID,accCode,accName',
                    'paymentAccount:accountID,accCode,accName',
                    'currency:coinsID,coinsName,coinsCode',
                    'entry:entryID,entryNo',
                ])
                ->whereIn('paymentID', $paymentIds)
                ->get()
                ->keyBy('paymentID');

        // ── بناء الصفوف بنفس ترتيب الاستعلام الموحّد وبنفس أعمدة التقرير السابقة ──
        $rows = [];

        foreach ($pageRows as $row) {
            if ((int) $row->kind === 1) {
                $v = $receiptsById->get((int) $row->id);
                if (!$v) {
                    continue; // صف حُذف بين الاستعلامين
                }

                $rows[] = [
                    'id'             => 'R' . $v->receiptID,
                    'date'           => $v->voucherDate?->format('Y-m-d'),
                    'voucher_type'   => 'قبض',
                    'voucher_no'     => $v->voucherNumber ?? ('RC-' . $v->receiptID),
                    'debit_account'  => $this->accountLabel($v->debitAccount),
                    'credit_account' => $this->accountLabel($v->creditAccount),
                    'entry_no'       => $v->entry ? (string) $v->entry->entryNo : '',
                    'currency'       => (string) ($v->currency?->coinsCode ?? ''),
                    'local_amount'   => (float) $v->localAmount,
                ];
            } else {
                $v = $paymentsById->get((int) $row->id);
                if (!$v) {
                    continue; // صف حُذف بين الاستعلامين
                }

                $rows[] = [
                    'id'             => 'P' . $v->paymentID,
                    'date'           => $v->voucherDate?->format('Y-m-d'),
                    'voucher_type'   => 'صرف',
                    'voucher_no'     => $v->voucherNumber ?? ('PV-' . $v->paymentID),
                    'debit_account'  => $this->accountLabel($v->beneficiaryAccount),
                    'credit_account' => $this->accountLabel($v->paymentAccount),
                    'entry_no'       => $v->entry ? (string) $v->entry->entryNo : '',
                    'currency'       => (string) ($v->currency?->coinsCode ?? ''),
                    'local_amount'   => (float) $v->localAmount,
                ];
            }
        }

        return [
            'rows'   => $rows,
            'totals' => ['local_amount' => $total],
            'meta'   => [
                'pagination' => [
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'per_page'     => $perPage,
                    'total'        => $count,
                ],
            ],
        ];
    }

    /**
     * تنسيق اسم الحساب (رمز - اسم).
     */
    private function accountLabel($account): string
    {
        if (!$account) {
            return '';
        }

        return trim(($account->accCode ?? '') . ' - ' . ($account->accName ?? ''));
    }
}
