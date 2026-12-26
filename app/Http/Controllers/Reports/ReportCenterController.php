<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Accounting\CharAccount;
use App\Models\Accounting\Coin;
use App\Models\Accounting\JournalEntry;
use App\Models\Customer;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\Item;
use App\Models\Purchases\PurchaseInvoice;
use App\Models\Sales\SalesInvoice;
use App\Models\Supplier;
use App\Reports\ReportEngine;
use App\Reports\ReportRegistry;
use App\Services\ChartAccountScope;
use App\Services\ReportViewResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * مركز التقارير — نقطة التحكم الواحدة لكل التقارير.
 *
 * التدفق:
 *  index()       → يقرأ الـ Registry ويرسل تعريفات التقارير للشاشة
 *  sources()     → بيانات القوائم المنسدلة (حسابات، أصناف، عملات...)
 *  data($key)    → JSON للتقرير عبر المحرك (rows + totals + columns)
 *  print($key)   → صفحة طباعة مستقلة
 *  export($key)  → تصدير CSV
 */
class ReportCenterController extends Controller
{
    // ════════════════════════════
    //  الشاشة الرئيسية
    // ════════════════════════════

    public function index(Request $request)
    {
        // تعريف التقرير المطلوب (أو التقرير الأول افتراضياً)
        $key = (string) $request->query('report', '');
        $report = $key !== '' && ReportRegistry::has($key)
            ? ReportRegistry::get($key)
            : ReportRegistry::all()[array_key_first(ReportRegistry::all())];

        // كل التعريفات (بما فيها الفلاتر والأعمدة) — تُرسم الشاشة ديناميكياً منها
        $definitions = [];

        foreach (ReportRegistry::all() as $item) {
            $definitions[] = [
                'key' => $item->key(),
                'title' => $item->title(),
                'description' => $item->description(),
                'icon' => $item->icon(),
                'category' => $item->category(),
                'filters' => $item->filters(),
                'columns' => $item->columns(),
            ];
        }

        return view('reports.center', [
            'definitions' => $definitions,
            'activeKey' => $report->key(),
            'urls' => [
                'data' => url('/reports/data'),
                'print' => url('/reports/print'),
                'export' => url('/reports/export'),
                'sources' => route('reports.sources'),
                'accounts' => route('reports.accounts'),
            ],
        ]);
    }

    // ════════════════════════════
    //  تعريفات التقارير للشاشة
    // ════════════════════════════

    public function definitions(): JsonResponse
    {
        $definitions = [];

        foreach (ReportRegistry::all() as $report) {
            $definitions[] = [
                'key' => $report->key(),
                'title' => $report->title(),
                'description' => $report->description(),
                'icon' => $report->icon(),
                'category' => $report->category(),
            ];
        }

        return $this->ok(['definitions' => $definitions]);
    }

    // ════════════════════════════════════════════
    //  مصادر القوائم المنسدلة للفلاتر
    // ════════════════════════════

    public function sources(): JsonResponse
    {
        // المصادر ثابتة نسبياً (حسابات/أصناف/عملات) — تُخزَّن مؤقتاً
        // لتفادي تنفيذ 4 استعلامات في كل فتح للشاشة.
        // v3: إزالة تكرار "الكل" من voucherTypes (الواجهة تضيفه كخيار افتراضي بقيمة فارغة)
        // v4: إضافة مصدر العملاء (فلتر العميل في ملخص التوزيع)
        // v5: إضافة مصدر فواتير الشراء (نافذة اختيار الفاتورة في ملخص التوزيع)
        // v6: إضافة مصادر نوع الحركة وأنواع التوزيع (فلاتر النوع)
        $sources = Cache::remember('reports.sources.v6', 3600, function () {

            $accounts = CharAccount::query()
                ->where('isPostable', 1)
                ->orderBy('accCode')
                ->get(['accountID', 'accCode', 'accName']);

            $items = Item::query()
                ->where('is_active', 1)
                ->orderBy('itemID')
                ->get(['itemID', 'itemName2']);

            $customers = Customer::query()
                ->where('is_active', 1)
                ->orderBy('CustomersName2')
                ->get(['CustomersID', 'CustomersName2']);

            // فواتير الشراء الموجودة فقط (آخر 500) — للنافذة المنبثقة في ملخص التوزيع
            // invoice_number فريد في الجدول فالقيمة تعمل معرّفاً آمناً للفلتر.
            $purchaseInvoices = PurchaseInvoice::query()
                ->leftJoin('characcount', 'characcount.accountID', '=', 'purchase_invoices.account_id')
                ->orderByDesc('purchase_invoice_id')
                ->limit(500)
                ->get([
                    'purchase_invoices.invoice_number',
                    'purchase_invoices.invoice_date',
                    'characcount.accName',
                ]);

            $coins = Coin::query()
                ->orderBy('coinsID')
                ->get(['coinsID', 'coinsName', 'coinsCode']);

            $docTypes = JournalEntry::query()
                ->select('docType')
                ->whereNotNull('docType')
                ->distinct()
                ->orderBy('docType')
                ->pluck('docType');

            return [
                'accounts' => $accounts->map(fn ($a) => [
                    'id' => $a->accountID,
                    'text' => trim($a->accCode.' - '.$a->accName),
                ])->values()->all(),
                'items' => $items->map(fn ($i) => [
                    'id' => $i->itemID,
                    'text' => $i->itemName2,
                ])->values()->all(),
                'coins' => $coins->map(fn ($c) => [
                    'id' => $c->coinsID,
                    'text' => $c->coinsName,
                ])->values()->all(),
                'customers' => $customers->map(fn ($c) => [
                    'id' => $c->CustomersID,
                    'text' => $c->CustomersName2,
                ])->values()->all(),
                'purchaseInvoices' => $purchaseInvoices->map(fn ($i) => [
                    'id' => $i->invoice_number,
                    'text' => trim(
                        ($i->invoice_number ?? '')
                        .($i->accName ? ' — '.$i->accName : '')
                        .($i->invoice_date ? ' ('.Carbon::parse($i->invoice_date)->format('Y-m-d').')' : '')
                    ),
                ])->values()->all(),
                'docTypes' => $docTypes->values()->all(),
                // "الكل" لا يُدرج هنا — الواجهة تضيفه تلقائياً كخيار أول بقيمة فارغة
                // (قيمة فارغة = بلا فلتر = كل السندات)
                'voucherTypes' => [
                    ['id' => 1, 'text' => 'سندات القبض'],
                    ['id' => 2, 'text' => 'سندات الصرف'],
                ],
                // طرق الدفع تختلف بين الموديلين: المبيعات تدعم "شبكة" والمشتريات لا
                'paymentMethodsSales' => [
                    ['id' => SalesInvoice::PAYMENT_CREDIT,  'text' => 'آجل'],
                    ['id' => SalesInvoice::PAYMENT_CASH,    'text' => 'نقد'],
                    ['id' => SalesInvoice::PAYMENT_BANK,    'text' => 'بنك / محفظة / صراف'],
                    ['id' => SalesInvoice::PAYMENT_NETWORK, 'text' => 'شبكة'],
                ],
                'paymentMethodsPurchases' => [
                    ['id' => PurchaseInvoice::PAYMENT_CREDIT, 'text' => 'آجل'],
                    ['id' => PurchaseInvoice::PAYMENT_CASH,   'text' => 'نقد'],
                    ['id' => PurchaseInvoice::PAYMENT_BANK,   'text' => 'بنك / محفظة / صراف'],
                ],
                // أنواع حركات المخزون — فلتر تقرير حركة الصنف
                'movementTypes' => [
                    ['id' => InventoryMovement::TYPE_SUPPLY,          'text' => 'توريد'],
                    ['id' => InventoryMovement::TYPE_ISSUE,           'text' => 'صرف'],
                    ['id' => InventoryMovement::TYPE_PURCHASE,        'text' => 'شراء'],
                    ['id' => InventoryMovement::TYPE_SALE,            'text' => 'بيع'],
                    ['id' => InventoryMovement::TYPE_PURCHASE_RETURN, 'text' => 'مرتجع شراء'],
                    ['id' => InventoryMovement::TYPE_SALE_RETURN,     'text' => 'مرتجع بيع'],
                    ['id' => InventoryMovement::TYPE_SORTING_OUT,     'text' => 'فرز (خروج)'],
                    ['id' => InventoryMovement::TYPE_SORTING_IN,      'text' => 'فرز (دخول)'],
                    ['id' => InventoryMovement::TYPE_DISTRIBUTION,    'text' => 'توزيع'],
                    ['id' => InventoryMovement::TYPE_SALE_DISTRIBUTION, 'text' => 'بيع توزيع (توثيقي)'],
                ],
                // أنواع التوزيع (جدول type) — فلتر تقرير تتبع المصدر
                'types' => DB::table('type')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($t) => ['id' => $t->id, 'text' => (string) $t->name])
                    ->values()
                    ->all(),
            ];
        });

        return $this->ok(['sources' => $sources]);
    }

    // ════════════════════════════════════════════
    //  بحث مصغّر (Lookup) — للعملاء/الموردين/الأصناف
    // ════════════════════════════════════════════

    /**
     * بحث بحد أقصى 20 نتيجة عن عميل/مورد/صنف (للفلاتر التي لا تُحمَّل كلها).
     *
     * القواعد:
     *  - الأنواع المسموحة فقط: customers, suppliers, items — وغيرها 404.
     *  - q < حرفين → قائمة فارغة بلا استعلام.
     *  - الهروب من % و _ في نمط LIKE عبر bindings (لا دمج في SQL خام).
     *
     * ملاحظة: تقريرا البيع والشراء يفلترون بـ account_id، لذا
     * العملاء والموردون يُرجعون accountID كـ id ليستقيم استخدام الفلتر مباشرة.
     */
    public function lookup(Request $request, string $type): JsonResponse
    {
        $allowed = ['customers', 'suppliers', 'items'];

        if (! in_array($type, $allowed, true)) {
            return $this->fail('نوع البحث غير مدعوم', 404);
        }

        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return $this->ok(['items' => []]);
        }

        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $rows = match ($type) {
            'customers' => Customer::query()
                ->whereNotNull('accountID')
                ->where('CustomersName2', 'like', $pattern)
                ->limit(20)
                ->get()
                ->map(fn ($c) => [
                    'id' => (int) $c->accountID,
                    'text' => (string) $c->CustomersName2,
                ]),
            'suppliers' => Supplier::query()
                ->whereNotNull('accountID')
                ->where('supName', 'like', $pattern)
                ->limit(20)
                ->get()
                ->map(fn ($s) => [
                    'id' => (int) $s->accountID,
                    'text' => (string) $s->supName,
                ]),
            default => Item::query()
                ->where('itemName2', 'like', $pattern)
                ->limit(20)
                ->get()
                ->map(fn ($i) => [
                    'id' => (int) $i->itemID,
                    'text' => (string) $i->itemName2,
                ]),
        };

        return $this->ok(['items' => $rows->values()->all()]);
    }

    // ════════════════════════════════════════════════════
    //  مودال اختيار الحساب — دليل الحسابات (خاص بالشاشة)
    // ════════════════════════════════════════════════════

    /**
     * بيانات مودال "3 حقول" (الحساب / من / إلى):
     *  - parents: الأبواب القابلة للاختيار (+ صف "الكل" يُضاف في الواجهة).
     *  - accounts: الحسابات التفصيلية المؤهلة مع حقل parent
     *    (لعرض الأبناء المباشرين فقط لكل أب في الوضعين من/إلى).
     *
     * الفلترة كلها محلية في المتصفح — طلب واحد لكل جلسة.
     * المصدر المشترك: ChartAccountScope (نفسه يستخدمه كشف الحساب).
     */
    public function accounts(): JsonResponse
    {
        $eligible = ChartAccountScope::eligible()->map(fn ($a) => [
            'accountID' => $a['accountID'],
            'accCode' => $a['accCode'],
            'accName' => $a['accName'],
            'parent' => $a['accParent'],
            'system_key' => $a['system_key'],
        ])->values();

        $tree = CharAccount::query()
            ->orderBy('accCode')
            ->get(['accountID', 'accParent', 'accCode', 'accName', 'isPostable', 'system_key'])
            ->map(fn ($a) => [
                'accountID' => (int) $a->accountID,
                'accParent' => $a->accParent !== null ? (int) $a->accParent : null,
                'accCode' => (string) $a->accCode,
                'accName' => (string) $a->accName,
                'isPostable' => (int) $a->isPostable,
                'system_key' => $a->system_key,
            ])
            ->values();

        // تحديد مجموعة التقييد لكل حساب مؤهل (customers / suppliers)
        $restrictKeys = ['customers', 'suppliers'];
        $treeById = collect($tree)->keyBy('accountID');

        $eligible = collect($eligible)->map(function ($a) use ($treeById, $restrictKeys) {
            $current = $treeById->get($a['accountID']);
            $group = null;
            $hops = 0;

            while ($current && $hops < 10) {
                $sk = is_array($current) ? ($current['system_key'] ?? null) : ($current->system_key ?? null);
                if (in_array($sk, $restrictKeys, true)) {
                    $group = $sk;
                    break;
                }
                $pid = is_array($current) ? ($current['accParent'] ?? null) : ($current->accParent ?? null);
                if (! $pid) {
                    break;
                }
                $current = $treeById->get($pid);
                $hops++;
            }

            $a['restrict_group'] = $group;

            return $a;
        })->values();

        return $this->ok([
            'parents' => ChartAccountScope::parents(),
            'eligible' => $eligible,
            'accounts' => $eligible,
            'tree' => $tree,
            'cached_at' => now()->toIso8601String(),
        ]);
    }

    // ════════════════════════════
    //  بيانات تقرير (JSON)
    // ════════════════════════════

    public function data(Request $request, string $key): JsonResponse
    {
        if (! ReportRegistry::has($key)) {
            return $this->fail('التقرير غير موجود', 404);
        }

        try {
            $result = ReportEngine::execute($key, $request->query->all());

            return $this->ok($result);
        } catch (\InvalidArgumentException $e) {
            Log::warning('[Reports] invalid filter', ['key' => $key, 'error' => $e->getMessage()]);

            return $this->fail('فلتر غير صالح', 422);
        } catch (\Throwable $e) {
            Log::error('[Reports] execution failed', ['key' => $key, 'error' => $e->getMessage()]);

            return $this->fail('تعذّر تنفيذ التقرير', 500);
        }
    }

    // ════════════════════════════
    //  الطباعة
    // ════════════════════════════

    public function print(Request $request, string $key)
    {
        if (! ReportRegistry::has($key)) {
            abort(404);
        }

        // B1: الطباعة تشمل كل الصفوف (all=true → التقرير يتجاوز pagination)
        try {
            $result = ReportEngine::execute($key, $request->query->all(), all: true);
        } catch (\Throwable $e) {
            Log::error('[Reports] execution failed', ['key' => $key, 'error' => $e->getMessage()]);
            abort(500, 'تعذّر تنفيذ التقرير');
        }
        $report = ReportRegistry::get($key);

        $resolved = app(ReportViewResolver::class)->for($report, $result['meta']);

        if ($resolved['mode'] === 'multi') {
            $rowsByAcc = collect($result['rows'])->groupBy('_account_id');
            $accounts = [];
            foreach ($result['meta']['accounts'] ?? [] as $acc) {
                $accounts[] = array_merge($acc, [
                    'rows' => $rowsByAcc->get($acc['id'], collect())->all(),
                ]);
            }

            return view('reports.multi-statement', [
                'report' => $report,
                'columns' => $result['columns'],
                'accounts' => $accounts,
                'meta' => $result['meta'],
                'filters' => $request->query->all(),
                'totals' => $result['totals'],
            ]);
        }

        return view('reports.print', [
            'report' => $report,
            'rows' => $result['rows'],
            'totals' => $result['totals'],
            'columns' => $result['columns'],
            'meta' => $result['meta'],
            'filters' => $request->query->all(),
        ]);
    }

    // ════════════════════════════
    //  تصدير CSV
    // ════════════════════════════

    public function export(Request $request, string $key)
    {
        if (! ReportRegistry::has($key)) {
            abort(404);
        }

        // B1: التصدير يشمل كل الصفوف (all=true → التقرير يتجاوز pagination)
        try {
            $result = ReportEngine::execute($key, $request->query->all(), all: true);
        } catch (\Throwable $e) {
            Log::error('[Reports] execution failed', ['key' => $key, 'error' => $e->getMessage()]);
            abort(500, 'تعذّر تصدير التقرير');
        }
        $report = ReportRegistry::get($key);

        $filename = $report->key().'-'.now()->format('Y-m-d').'.csv';

        // البحث السريع (_q) يُطبَّق في التصدير كما في الطباعة
        $quickQuery = trim((string) ($request->query('_q') ?? ''));
        $rows = $result['rows'];
        if ($quickQuery !== '') {
            $needle = mb_strtolower($quickQuery);
            $rows = array_values(array_filter($rows, function ($row) use ($needle) {
                $haystack = mb_strtolower(implode(' ', array_map(fn ($v) => (string) $v, $row)));
                return mb_strpos($haystack, $needle) !== false;
            }));
        }
        $columns = $result['columns'];
        $totals = $result['totals'];

        return response()->streamDownload(function () use ($columns, $rows, $totals) {
            $out = fopen('php://output', 'w');

            // مكافحة حقن CSV: خلية نصية تبدأ برمز تنفيذ محتمل (=+-@ tab CR)
            // تُسبَق بعلامة اقتباس حتى تتعامل معها Excel كنص
            $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/u', $v) ? "'".$v : $v;

            // BOM لعرض العربية بشكل صحيح في Excel
            fwrite($out, "\xEF\xBB\xBF");

            // رأس الجدول
            fputcsv($out, array_map($safe, array_column($columns, 'label')));

            // الصفوف
            foreach ($rows as $row) {
                $line = [];
                foreach ($columns as $col) {
                    $line[] = $safe($row[$col['key']] ?? '');
                }
                fputcsv($out, $line);
            }

            // صف الإجماليات (footer=sum) وصف الختام (footer=last = آخر صف مرئي)
            $hasFooter = ! empty($totals)
                || collect($columns)->contains(fn ($c) => ($c['footer'] ?? '') === 'last');

            if ($hasFooter) {
                $lastRow = $rows !== []
                    ? $rows[array_key_last($rows)]
                    : null;

                $line = [];
                foreach ($columns as $col) {
                    $footer = $col['footer'] ?? '';

                    if ($footer === 'sum') {
                        $value = $totals[$col['key']] ?? '';
                    } elseif ($footer === 'last') {
                        // قيمة آخر صف مرئي — وإن لم يوجد صف تبقى فارغة
                        $value = $lastRow[$col['key']] ?? '';
                    } else {
                        $value = '';
                    }

                    $line[] = $safe($value);
                }
                fputcsv($out, $line);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    // ════════════════════════════════════════════
    //  أدوات الاستجابة الموحدة
    // ════════════════════════════

    private function ok(array $data = [], int $status = 200): JsonResponse
    {
        return response()->json(array_merge(['success' => true], $data), $status);
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }
}
