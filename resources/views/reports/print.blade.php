<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>{{ $report->title() }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Segoe UI', Tahoma, Arial, sans-serif;
            font-size: 11pt;
            direction: rtl;
            color: #000;
            background: #f1f3f5;
            padding: 15px;
        }

        /* ══════════════════════════════════════════════════════
           صفحة الطباعة — كل صفحة كتلة مستقلة بترقيمها الصحيح
           ══════════════════════════════════════════════════════ */
        .print-page {
            position: relative;
            min-height: 277mm;
            padding: 15px 15px 55px;
            margin-bottom: 15px;
            background: #fff;
            box-shadow: 0 1px 6px rgba(0, 0, 0, .1);
            page-break-after: always;
            break-after: page;
        }
        .print-page:last-of-type {
            page-break-after: auto;
            break-after: auto;
            margin-bottom: 0;
        }

        /* Header */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            padding-bottom: 10px;
            border-bottom: 2px solid #0d6efd;
            margin-bottom: 15px;
        }
        .header-right { text-align: right; }
        .header-left  { text-align: left; }
        .doc-type { font-size: 16pt; font-weight: 700; color: #0d6efd; margin-bottom: 5px; }
        .company-name { font-size: 13pt; font-weight: 700; color: #333; }
        .meta-line { font-size: 10pt; color: #555; line-height: 1.6; font-weight: 600; }

        /* Filters Summary */
        .filters-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 15px; }
        .filter-chip {
            border: 1px solid #b6d4fe;
            background: #e7f1ff;
            color: #084298;
            border-radius: 12px;
            padding: 3px 12px;
            font-size: 9.5pt;
            font-weight: 600;
        }

        /* Report Table */
        .report-table { width: 100%; border-collapse: collapse; margin-bottom: 15px; font-size: 10pt; }
        .report-table thead { display: table-header-group; }
        .report-table thead th {
            background: #e7f1ff;
            color: #0d6efd;
            font-weight: 700;
            padding: 7px 6px;
            border: 1px solid #b6d4fe;
            text-align: center;
        }
        .report-table tbody td { padding: 6px; border: 1px solid #dee2e6; text-align: center; font-weight: 600; }
        .report-table tbody td.text-start { text-align: right; }
        .report-table tbody td.text-end   { text-align: left; }
        .report-table tbody tr:nth-child(even) { background: #f8f9fa; }
        .report-table tfoot td {
            background: #fff3cd;
            border: 1px solid #ffda6a;
            font-weight: 700;
            text-align: center;
            padding: 7px 6px;
        }
        .report-table tfoot td.text-end { text-align: left; }
        .no-data { text-align: center; padding: 25px !important; color: #6c757d; }
        .report-table tr { page-break-inside: avoid; }

        /* Totals */
        .totals { width: 100%; border-collapse: collapse; margin-bottom: 15px; font-size: 10.5pt; }
        .totals td { border: 1px solid #dee2e6; padding: 7px 10px; }
        .totals td.label { background: #f8f9fa; color: #555; font-weight: 600; width: 25%; }
        .totals td.value { font-weight: 700; text-align: left; direction: ltr; }

        /* Signatures */
        .signatures { display: flex; justify-content: space-around; margin-top: 40px; page-break-inside: avoid; }
        .signature {
            text-align: center;
            font-weight: 700;
            font-size: 11pt;
            min-width: 130px;
            border-top: 1px dashed #000;
            padding-top: 6px;
        }

        /* Footer — أسفل كل صفحة مطبوعة */
        .footer {
            position: absolute;
            bottom: 10px;
            left: 15px;
            right: 15px;
            padding: 8px 0 0;
            border-top: 1px solid #dee2e6;
            font-size: 9pt;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: 600;
        }
        .footer-right { text-align: right; color: #6c757d; flex: 1; }
        .footer-center { text-align: center; color: #0d6efd; font-weight: 700; flex: 1; }
        .footer-left { text-align: left; color: #198754; font-weight: 700; flex: 1; }

        .no-print { margin: 20px 0; text-align: center; }
        .no-print button {
            padding: 10px 30px;
            font-size: 14px;
            color: #fff;
            border: none;
            border-radius: 6px;
            cursor: pointer;
            font-weight: 700;
            margin: 0 5px;
        }
        .btn-print { background: #0d6efd; }
        .btn-closew { background: #6c757d; }

        /* ═══════════════ Amount colors ═══════════════ */
        .amount-debit  { color: #dc3545; font-weight: 600; }
        .amount-credit { color: #198754; font-weight: 600; }
        .amount-pos    { color: #198754; font-weight: 600; }
        .amount-neg    { color: #dc3545; font-weight: 600; }
        .amount-red    { color: #dc3545; font-weight: 600; }
        .amount-green  { color: #198754; font-weight: 600; }

        /* ═══════════════ Print-specific rules ═══════════════ */
        @media print {
            body {
                padding: 0;
                background: #fff;
            }

            .no-print { display: none !important; }

            .print-page {
                min-height: 277mm;   /* A4 (297mm) − هامشان (10mm × 2) */
                margin: 0;
                padding: 0 0 14mm;
                box-shadow: none;
            }

            .footer {
                bottom: 0;
                left: 0;
                right: 0;
                padding: 6px 0 0;
            }
        }

        @page {
            size: A4;
            margin: 10mm;
        }
    </style>
</head>
<body>

@php
    // ══════ فلتر البحث السريع (يُمرَّر من JS عبر _q) ══════
    $quickQuery = trim((string) ($filters['_q'] ?? ''));
    if ($quickQuery !== '') {
        $rows = array_values(array_filter($rows, function ($r) use ($quickQuery) {
            $haystack = mb_strtolower(implode(' ', array_map(fn ($v) => (string) $v, $r)));
            return mb_strpos($haystack, mb_strtolower($quickQuery)) !== false;
        }));
    }

    // ══════ تقسيم الصفوف إلى صفحات طباعة حقيقية ══════
    $perPage = max(1, (int) config('reports.print_rows_per_page', 20));
    $pages = $rows === [] ? [[]] : array_chunk($rows, $perPage);
    $totalPages = count($pages);

    // الفلاتر المُطبَّقة (بأسمائها المقروءة)
    $filterLabels = collect($report->filters())->pluck('label', 'key');
    $filterDisplay = (array) ($meta['filter_display'] ?? []);
    $applied = collect($filters)
        ->except(['page', '_q'])
        ->filter(fn ($value, $key) => $value !== '' && $value !== null && $filterLabels->has($key));

    // الإجماليات الإضافية (مفاتيح KPI لا تظهر في تذييل الجدول) — بلا تكرار
    $footerKeys = collect($columns)
        ->filter(fn ($c) => in_array($c['footer'] ?? '', ['sum', 'last'], true))
        ->pluck('key')->all();
    $extraTotals = collect($totals)->reject(fn ($v, $k) => in_array($k, $footerKeys, true));
    $totalsLabels = (array) ($meta['totals_labels'] ?? []);
    $hasFooterCols = count($rows) > 0 && collect($columns)->contains(fn ($c) => ! empty($c['footer']));
@endphp

@foreach ($pages as $pageIndex => $pageRows)
    @php $isLast = ($pageIndex === $totalPages - 1); @endphp

    <div class="print-page">

        {{-- Header --}}
        <div class="header">
            <div class="header-right">
                <div class="doc-type">{{ $report->title() }}</div>
                <div class="company-name">نظام إدارة الموارد</div>
                <div class="meta-line">{{ $report->description() }}</div>
            </div>
            <div class="header-left">
                <div class="meta-line">تاريخ الطباعة: {{ now()->format('Y-m-d H:i') }}</div>
                <div class="meta-line">عدد السجلات: {{ count($rows) }}</div>
                <div class="meta-line">صفحة {{ $pageIndex + 1 }} من {{ $totalPages }}</div>
            </div>
        </div>

        {{-- الفلاتر المُطبَّقة (الصفحة الأولى فقط) --}}
        @if ($pageIndex === 0 && ($applied->isNotEmpty() || $quickQuery !== ''))
            <div class="filters-bar">
                @foreach ($applied as $key => $value)
                    <span class="filter-chip">
                        {{ $filterLabels[$key] }}: {{ $filterDisplay[$key] ?? $value }}
                    </span>
                @endforeach
                @if ($quickQuery !== '')
                    <span class="filter-chip">بحث: {{ $quickQuery }}</span>
                @endif
            </div>
        @endif

        {{-- جدول التقرير --}}
        <table class="report-table">
            <thead>
                <tr>
                    @foreach ($columns as $column)
                        <th>{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($pageRows as $row)
                    <tr>
                        @foreach ($columns as $column)
                            @php
                                $value = $row[$column['key']] ?? null;
                                $type = $column['type'] ?? 'text';
                                $alignClass = in_array($type, ['money', 'number'])
                                    ? 'text-end'
                                    : ($type === 'date' ? '' : 'text-start');

                                $amountClass = '';
                                if ($value !== null && $value !== '' && (float) $value != 0) {
                                    $negative = (float) $value < 0;
                                    if (($column['color'] ?? '') === 'red') {
                                        $amountClass = 'amount-red';
                                    } elseif (($column['color'] ?? '') === 'green') {
                                        $amountClass = $negative ? 'amount-red' : 'amount-green';
                                    } elseif ($negative && in_array($type, ['money', 'number'])) {
                                        $amountClass = 'amount-neg';
                                    } elseif ($column['key'] === 'debit' && (float) $value > 0) {
                                        $amountClass = 'amount-debit';
                                    } elseif ($column['key'] === 'credit' && (float) $value > 0) {
                                        $amountClass = 'amount-credit';
                                    } elseif ($column['key'] === 'balance') {
                                        $amountClass = (float) $value < 0 ? 'amount-neg' : 'amount-pos';
                                    }
                                }
                            @endphp
                            <td class="{{ trim($alignClass . ' ' . $amountClass) }}">
                                @if ($value === null || $value === '')
                                    —
                                @elseif ($type === 'money')
                                    {{ \App\Support\Money::format($value) }}
                                @elseif ($type === 'number')
                                    {{ number_format((float) $value, 3) }}
                                @else
                                    {{ $value }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr>
                        <td class="no-data" colspan="{{ count($columns) }}">
                            لا توجد بيانات مطابقة للفلاتر المحددة
                        </td>
                    </tr>
                @endforelse
            </tbody>
            {{-- تذييل الإجماليات في الصفحة الأخيرة فقط --}}
            @if ($isLast && $hasFooterCols)
                <tfoot>
                    <tr>
                        @foreach ($columns as $column)
                            @php
                                $footer = $column['footer'] ?? '';
                                $totalValue = $totals[$column['key']] ?? null;
                                $alignClass = in_array($column['type'] ?? '', ['money', 'number']) ? 'text-end' : '';

                                $amountClass = '';
                                if ($totalValue !== null && (float) $totalValue != 0) {
                                    $negative = (float) $totalValue < 0;
                                    if (($column['color'] ?? '') === 'red') {
                                        $amountClass = 'amount-red';
                                    } elseif (($column['color'] ?? '') === 'green') {
                                        $amountClass = $negative ? 'amount-red' : 'amount-green';
                                    } elseif ($negative && in_array($column['type'] ?? '', ['money', 'number'])) {
                                        $amountClass = 'amount-neg';
                                    } elseif ($column['key'] === 'debit' && (float) $totalValue > 0) {
                                        $amountClass = 'amount-debit';
                                    } elseif ($column['key'] === 'credit' && (float) $totalValue > 0) {
                                        $amountClass = 'amount-credit';
                                    } elseif ($column['key'] === 'balance') {
                                        $amountClass = (float) $totalValue < 0 ? 'amount-neg' : 'amount-pos';
                                    }
                                }
                            @endphp
                            <td class="{{ trim($alignClass . ' ' . $amountClass) }}">
                                @if ($footer === 'sum' && $totalValue !== null)
                                    {{ ($column['type'] ?? '') === 'number' ? number_format((float) $totalValue, 3) : \App\Support\Money::format($totalValue) }}
                                @elseif ($footer === 'last')
                                    {{ $totalValue !== null ? \App\Support\Money::format($totalValue) : '—' }}
                                @else
                                    &nbsp;
                                @endif
                            </td>
                        @endforeach
                    </tr>
                </tfoot>
            @endif
        </table>

        @if ($isLast)
            {{-- الإجماليات الإضافية (مفاتيح KPI لا تظهر في تذييل الجدول) --}}
            @if ($extraTotals->isNotEmpty())
                <table class="totals">
                    @foreach ($extraTotals as $key => $value)
                        @php $column = collect($columns)->firstWhere('key', $key); @endphp
                        <tr>
                            <td class="label">{{ $column['label'] ?? ($totalsLabels[$key] ?? $key) }}</td>
                            <td class="value">{{ \App\Support\Money::format($value) }}</td>
                        </tr>
                    @endforeach
                </table>
            @endif

            {{-- التوقيعات --}}
            <div class="signatures">
                <div class="signature">المحاسب</div>
                <div class="signature">المراجع</div>
                <div class="signature">مدير الحسابات</div>
            </div>
        @endif

        {{-- التذييل — أسفل كل صفحة --}}
        <div class="footer">
            <span class="footer-right">جميع الحقوق محفوظة لشركة بيتاسيس ©</span>
            <span class="footer-center">صفحة {{ $pageIndex + 1 }} من {{ $totalPages }}</span>
            <span class="footer-left">المستخدم: {{ auth()->user()?->name ?? 'مدير النظام' }}</span>
        </div>

    </div>
@endforeach

{{-- أزرار الطباعة (لا تُطبع) --}}
<div class="no-print">
    <button class="btn-print" onclick="window.print()">🖨️ طباعة</button>
    <button class="btn-closew" onclick="window.close()">إغلاق</button>
</div>

</body>
</html>
