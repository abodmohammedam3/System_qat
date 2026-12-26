<?php

namespace Tests\Feature\Accounting;

use App\Exceptions\PeriodClosedException;
use App\Models\Accounting\CharAccount;
use App\Models\Accounting\FiscalClosing;
use App\Models\Accounting\FiscalClosingAccount;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalEntryLine;
use App\Reports\Accounting\TrialBalanceReport;
use App\Services\Accounting\PeriodClosingService;
use App\Services\JournalEntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PeriodClosingTest extends TestCase
{
    use RefreshDatabase;

    private PeriodClosingService $service;
    private int $cashId;
    private int $revenueId;
    private int $expenseId;
    private int $retainedId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(PeriodClosingService::class);

        DB::table('coins')->insert([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
            'is_active'         => 1,
        ]);

        $this->cashId     = $this->account('1101', 'الصندوق', 'cash', 0, true);
        $this->revenueId  = $this->account('4101', 'إيرادات المبيعات', 'sales_revenue', 1, true);
        $this->expenseId  = $this->account('5201', 'الرواتب والأجور', 'salaries_wages', 0, true);
        $this->retainedId = $this->account('34', 'الأرباح المحتجزة', 'retained_earnings', 1, false);
    }

    private function account(string $code, string $name, string $key, int $nature, bool $postable): int
    {
        return (int) DB::table('characcount')->insertGetId([
            'accCode'   => $code,
            'accName'   => $name,
            'system_key' => $key,
            'nature'    => $nature,
            'isPostable' => $postable ? 1 : 0,
            'IsActive'  => 1,
        ], 'accountID');
    }

    private function makeEntry(string $date, int $debitAcc, int $creditAcc, float $amount): int
    {
        $id = JournalEntryService::create([
            'entryDate'   => $date,
            'docType'     => 'test',
            'docNumber'   => 'T-' . uniqid(),
            'description' => 'قيد اختبار',
            'lines'       => [
                [
                    'accountID' => $debitAcc, 'debit' => $amount, 'credit' => 0,
                    'localDebit' => $amount, 'localCredit' => 0, 'exchangRate' => 1,
                ],
                [
                    'accountID' => $creditAcc, 'debit' => 0, 'credit' => $amount,
                    'localDebit' => 0, 'localCredit' => $amount, 'exchangRate' => 1,
                ],
            ],
        ]);

        $this->assertNotNull($id, 'فشل إنشاء قيد الاختبار (قد يكون التاريخ مقفلاً)');

        return $id;
    }

    public function test_daily_close_blocks_posting_and_reopen_allows_it(): void
    {
        $this->makeEntry('2026-03-10', $this->cashId, $this->revenueId, 100);

        $closing = $this->service->close('day', '2026-03-10', '2026-03-10', null, 'إقفال يومي');
        $this->assertSame('closed', $closing['status']);
        $this->assertTrue(FiscalClosing::where('id', $closing['id'])->where('status', 'closed')->exists());
        $this->assertGreaterThan(0, FiscalClosingAccount::where('closing_id', $closing['id'])->count());

        // منع الإنشاء داخل الفترة المقفلة
        try {
            $this->makeEntry('2026-03-10', $this->cashId, $this->revenueId, 50);
            $this->fail('يجب رفض القيد داخل فترة مقفلة');
        } catch (PeriodClosedException $e) {
            $this->assertStringContainsString('مقفلة', $e->getMessage());
        }

        // منع التعديل والحذف داخل الفترة المقفلة
        $entryId = JournalEntry::where('docType', 'test')->first()->entryID;
        try {
            JournalEntryService::delete((int) $entryId);
            $this->fail('يجب رفض حذف قيد داخل فترة مقفلة');
        } catch (PeriodClosedException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // تاريخ خارج الفترة يُقبل
        $outside = $this->makeEntry('2026-03-11', $this->cashId, $this->revenueId, 25);
        $this->assertNotNull($outside);

        // إعادة الفتح تسمح بالترحيل مرة أخرى
        $reopened = $this->service->reopen($closing['id'], null, 'إعادة فتح للتصحيح');
        $this->assertSame('reopened', $reopened['status']);
        $this->assertNotNull($reopened['reopened_at']);

        $afterReopen = $this->makeEntry('2026-03-10', $this->cashId, $this->revenueId, 50);
        $this->assertNotNull($afterReopen);
        $this->assertTrue(FiscalClosing::where('id', $closing['id'])->where('status', 'reopened')->exists());
    }

    public function test_monthly_close_blocks_all_dates_in_period_and_overlap_is_rejected(): void
    {
        $this->service->close('month', '2026-03-01', '2026-03-31');

        $this->expectException(PeriodClosedException::class);
        $this->makeEntry('2026-03-15', $this->cashId, $this->revenueId, 10);
    }

    public function test_overlapping_closing_is_rejected(): void
    {
        $this->service->close('month', '2026-03-01', '2026-03-31');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('تتقاطع');
        $this->service->close('day', '2026-03-10', '2026-03-10');
    }

    public function test_year_end_closing_entry_is_balanced_and_carries_to_next_year(): void
    {
        // إيرادات 1000 ومصروفات 400 ⇒ صافي ربح 600
        $this->makeEntry('2026-06-01', $this->cashId, $this->revenueId, 1000);
        $this->makeEntry('2026-06-15', $this->expenseId, $this->cashId, 400);

        // منع إقفال سنة لاحقة قبل فتح/إقفال سابقة غير مطلوب؛ نغلق 2026 مباشرة
        $closing = $this->service->close('year', '2026-01-01', '2026-12-31', null, 'إقفال السنة');
        $this->assertNotNull($closing['carry_entry_id']);
        $this->assertNotNull($closing['opening_entry_id']);

        // 1) قيد الإقفال السنوي: متوازن (مدين = دائن)
        $carryLines = JournalEntryLine::where('entryID', $closing['carry_entry_id'])->get();
        $sumD = round((float) $carryLines->sum('localDebit'), 2);
        $sumC = round((float) $carryLines->sum('localCredit'), 2);
        $this->assertSame($sumD, $sumC);
        $this->assertSame(1000.0, $sumD);

        // 2) حسابات الأرباح/الخسائر صفرت والأرباح المحتجزة استلمت 600 دائن (حتى نهاية 2026)
        $revNet = $this->netBalance($this->revenueId, '2026-12-31');
        $expNet = $this->netBalance($this->expenseId, '2026-12-31');
        $retNet = $this->netBalance($this->retainedId, '2026-12-31');
        $this->assertEqualsWithDelta(0.0, $revNet, 0.01);
        $this->assertEqualsWithDelta(0.0, $expNet, 0.01);
        $this->assertEqualsWithDelta(-600.0, $retNet, 0.01);

        // 3) القيد الافتتاحي للسنة التالية متوازن ومؤرخ 2027-01-01
        $openingEntry = JournalEntry::find($closing['opening_entry_id']);
        $this->assertNotNull($openingEntry);
        $this->assertSame('2027-01-01', $openingEntry->entryDate->format('Y-m-d'));
        $openLines = JournalEntryLine::where('entryID', $closing['opening_entry_id'])->get();
        $this->assertSame(
            round((float) $openLines->sum('localDebit'), 2),
            round((float) $openLines->sum('localCredit'), 2)
        );
        $this->assertSame(600.0, round((float) $openLines->sum('localDebit'), 2));
        // النقد 1000-400=600 مدين، والأرباح المحتجزة 600 دائن في الافتتاحي
        $this->assertEqualsWithDelta(600.0, $this->lineNet($openLines, $this->cashId), 0.01);
        $this->assertEqualsWithDelta(-600.0, $this->lineNet($openLines, $this->retainedId), 0.01);

        // 4) إقفال سنة يمنع الترحيل داخلها
        $this->expectException(PeriodClosedException::class);
        $this->makeEntry('2026-12-31', $this->cashId, $this->revenueId, 1);
    }

    public function test_reopening_year_deletes_closing_and_opening_entries(): void
    {
        $this->makeEntry('2026-06-01', $this->cashId, $this->revenueId, 500);
        $this->makeEntry('2026-06-15', $this->expenseId, $this->cashId, 200);
        $closing = $this->service->close('year', '2026-01-01', '2026-12-31');

        $carryId = $closing['carry_entry_id'];
        $openId = $closing['opening_entry_id'];
        $this->assertNotNull(JournalEntry::find($carryId));
        $this->assertNotNull(JournalEntry::find($openId));

        $this->service->reopen($closing['id']);

        $this->assertNull(JournalEntry::find($carryId));
        $this->assertNull(JournalEntry::find($openId));

        // يمكن الترحيل داخل 2026 مرة أخرى
        $newEntry = $this->makeEntry('2026-12-31', $this->cashId, $this->revenueId, 50);
        $this->assertNotNull($newEntry);
    }

    public function test_trial_balance_uses_closing_snapshot_for_later_period(): void
    {
        $this->makeEntry('2026-06-01', $this->cashId, $this->revenueId, 1000);
        $this->makeEntry('2026-06-15', $this->expenseId, $this->cashId, 400);
        $this->service->close('year', '2026-01-01', '2026-12-31');

        // حركة في 2027
        $this->makeEntry('2027-02-01', $this->cashId, $this->revenueId, 150);

        $report = (new TrialBalanceReport())->run([
            'date_from' => '2027-01-01',
            'date_to'   => '2027-12-31',
        ]);

        $byCode = collect($report['rows'])->keyBy('code');

        // افتتاحي 2027: النقد 600 مدين، الأرباح المحتجزة 600 دائن
        $this->assertEqualsWithDelta(600.0, (float) $byCode['1101']['opening_debit'], 0.01);
        $this->assertEqualsWithDelta(600.0, (float) $byCode['34']['opening_credit'], 0.01);

        // حركة 2027 لا تتضمن القيد الافتتاحي (لا تكرار)
        $this->assertEqualsWithDelta(150.0, (float) $byCode['1101']['debit'], 0.01);
        $this->assertEqualsWithDelta(150.0, (float) $byCode['4101']['credit'], 0.01);

        // ختامي النقد 750، الأرباح المحتجزة 600 دائن، إيرادات 2027 غير المقفلة 150 دائن
        $this->assertEqualsWithDelta(750.0, (float) $byCode['1101']['closing_debit'], 0.01);
        $this->assertEqualsWithDelta(600.0, (float) $byCode['34']['closing_credit'], 0.01);
        $this->assertEqualsWithDelta(150.0, (float) $byCode['4101']['closing_credit'], 0.01);

        // توازن الميزان: مجموع الختامي مدين = دائن
        $this->assertSame($report['totals']['closing_debit'], $report['totals']['closing_credit']);
    }

    public function test_settings_closings_endpoints_close_and_reopen(): void
    {
        $this->withoutMiddleware();

        $res = $this->postJson(route('settings.system.closings.close'), [
            'type'         => 'day',
            'period_start' => '2026-05-01',
            'period_end'   => '2026-05-01',
            'notes'        => 'via endpoint',
        ]);

        $res->assertStatus(200)->assertJson(['ok' => true]);
        $id = $res->json('data.id');
        $this->assertNotNull($id);

        $list = $this->getJson(route('settings.system.closings.index'));
        $list->assertStatus(200)->assertJson(['ok' => true]);
        $this->assertNotEmpty($list->json('data'));

        $reopen = $this->postJson(route('settings.system.closings.reopen', $id), ['notes' => 'reopen']);
        $reopen->assertStatus(200)->assertJson(['ok' => true, 'data' => ['status' => 'reopened']]);

        // إقفال متداخل عبر الـ endpoint يُرفض برسالة عربية
        $this->postJson(route('settings.system.closings.close'), [
            'type' => 'day', 'period_start' => '2026-05-01', 'period_end' => '2026-05-01',
        ])->assertStatus(200);
        $this->postJson(route('settings.system.closings.close'), [
            'type' => 'day', 'period_start' => '2026-05-01', 'period_end' => '2026-05-01',
        ])->assertStatus(422)->assertJson(['ok' => false]);
    }

    public function test_reopen_blocked_when_later_period_is_closed(): void
    {
        $march = $this->service->close('month', '2026-03-01', '2026-03-31');
        $this->service->close('month', '2026-04-01', '2026-04-30');

        $this->expectException(\RuntimeException::class);
        $this->service->reopen($march['id']);
    }

    private function netBalance(int $accountId, ?string $throughDate = null): float
    {
        $q = JournalEntryLine::query()
            ->join('journal_entries as je', 'je.entryID', '=', 'journal_entry_lines.entryID')
            ->where('journal_entry_lines.accountID', $accountId);

        if ($throughDate !== null) {
            $q->where('je.entryDate', '<=', $throughDate);
        }

        $row = $q->selectRaw('COALESCE(SUM(journal_entry_lines.localDebit),0) - COALESCE(SUM(journal_entry_lines.localCredit),0) as net')
            ->first();
        return round((float) ($row->net ?? 0), 2);
    }

    private function lineNet($lines, int $accountId): float
    {
        $accountLines = $lines->where('accountID', $accountId);
        return round(
            (float) $accountLines->sum('localDebit') - (float) $accountLines->sum('localCredit'),
            2
        );
    }
}
