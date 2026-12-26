<?php

namespace Tests\Feature;

use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\PeriodClosedException;
use App\Reports\ReportEngine;
use App\Reports\ReportRegistry;
use App\Services\AccountBalanceService;
use App\Services\Accounting\PeriodClosingService;
use App\Services\JournalEntryService;
use App\Services\Sync\SyncDumpService;
use App\Services\Sync\SyncOutboxService;
use App\Support\NumberFormat;
use App\Support\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * اختبار E2E شامل لإغلاق كل بنود خطة التنفيذ (المراحل 1–6).
 */
class PlanEndToEndClosureTest extends TestCase
{
    use RefreshDatabase;

    private int $coinId;
    private int $boxAccountId;
    private int $capitalAccountId;
    private int $revenueAccountId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        SystemSetting::clearCache();

        $this->coinId = (int) DB::table('coins')->insertGetId([
            'coinsName'         => 'ريال يمني',
            'coinsCode'         => 'YER',
            'coinsExchangeRate' => 1,
            'coinsSystem'       => 1,
            'is_active'         => 1,
        ]);

        $this->boxAccountId = (int) DB::table('characcount')->insertGetId([
            'accCode'    => '1001',
            'accName'    => 'الصندوق الرئيسي',
            'accLevel'   => 2,
            'nature'     => 0,
            'isPostable' => 1,
            'IsActive'   => 1,
        ]);

        DB::table('boxes')->insert([
            'boxName'   => 'الصندوق الرئيسي',
            'accountID' => $this->boxAccountId,
            'coinsID'   => $this->coinId,
            'is_active' => 1,
        ]);

        $this->capitalAccountId = (int) DB::table('characcount')->insertGetId([
            'accCode'    => '3001',
            'accName'    => 'رأس المال',
            'accLevel'   => 2,
            'nature'     => 1,
            'isPostable' => 1,
            'IsActive'   => 1,
        ]);

        $this->revenueAccountId = (int) DB::table('characcount')->insertGetId([
            'accCode'    => '4001',
            'accName'    => 'إيراد مبيعات',
            'accLevel'   => 2,
            'nature'     => 1,
            'isPostable' => 1,
            'IsActive'   => 1,
            'system_key' => 'sales_revenue',
        ]);
    }

    public function test_phase1_overdraft_policy_and_http_422_and_negative_accounts_report(): void
    {
        // 1) الافتراضي: السحب على المكشوف ممنوع
        $this->assertFalse(SystemSetting::bool('allow_overdraft', false));

        try {
            AccountBalanceService::assertSufficientBalance($this->boxAccountId, 5000, 1.0, 'اختبار صرف');
            $this->fail('يجب منع الصرف عندما يكون الصندوق صفرياً والسياسة معطلة.');
        } catch (InsufficientBalanceException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('غير كافٍ', $e->getMessage());
        }

        // 2) تفعيل السياسة عبر مسار إعدادات النظام
        $this->putJson('/settings/system/general', ['allow_overdraft' => true])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.allow_overdraft', true);

        // الآن يمر الصرف بلا استثناء
        AccountBalanceService::assertSufficientBalance($this->boxAccountId, 5000, 1.0, 'اختبار مع تفعيل المكشوف');

        // 3) تعطيل السياسة مجدداً
        $this->putJson('/settings/system/general', ['allow_overdraft' => false])
            ->assertOk()
            ->assertJsonPath('data.allow_overdraft', false);

        // 4) إنشاء رصيد سالب تاريخي (-15,000) في الصندوق للتحقق من تقرير الجرد (قراءة فقط)
        JournalEntryService::create([
            'entryDate'   => '2026-03-01',
            'description' => 'قيد تاريخي سبب عجزاً',
            'status'      => 'posted',
            'lines'       => [
                [
                    'accountID'   => $this->capitalAccountId,
                    'debit'       => 15000, 'credit' => 0,
                    'localDebit'  => 15000, 'localCredit' => 0,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
                [
                    'accountID'   => $this->boxAccountId,
                    'debit'       => 0, 'credit' => 15000,
                    'localDebit'  => 0, 'localCredit' => 15000,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
            ],
        ]);

        $this->assertTrue(ReportRegistry::has('negative-accounts'));
        $report = ReportEngine::execute('negative-accounts', ['scope' => 'cash_banks']);

        $this->assertTrue((bool) ($report['meta']['read_only'] ?? false));
        $this->assertCount(1, $report['rows']);
        $this->assertEqualsWithDelta(-15000.0, (float) $report['rows'][0]['local_balance'], 0.01);
        $this->assertEqualsWithDelta(15000.0, (float) $report['rows'][0]['shortage'], 0.01);
        $this->assertStringContainsString('سند قبض', $report['rows'][0]['suggested_action']);

        // التأكد أن التقرير لم يعدّل أي بيانات
        $this->assertSame(1, DB::table('journal_entries')->count());
    }

    public function test_phase2_and_phase4_reports_contract_and_number_format(): void
    {
        // إيداع وإيراد لضمان حركة في التقارير
        JournalEntryService::create([
            'entryDate'   => '2026-03-05',
            'description' => 'إيراد نقدي',
            'status'      => 'posted',
            'lines'       => [
                [
                    'accountID'   => $this->boxAccountId,
                    'debit'       => 25000, 'credit' => 0,
                    'localDebit'  => 25000, 'localCredit' => 0,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
                [
                    'accountID'   => $this->revenueAccountId,
                    'debit'       => 0, 'credit' => 25000,
                    'localDebit'  => 0, 'localCredit' => 25000,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
            ],
        ]);

        // Phase 2: دفتر الأستاذ يطلب الفلتر ولا يُنفذ بدون اختيار
        $tb = ReportEngine::execute('trial-balance', [
            'date_from' => '2026-03-01',
            'date_to'   => '2026-03-31',
        ]);
        $this->assertArrayHasKey('filter_display', $tb['meta']);
        $this->assertNotEmpty($tb['rows']);

        // Phase 4: لا نتائج بلا فلتر + تنسيق موحد
        $this->getJson('/operation/sales/invoices/list?search=')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.requires_filter', true);

        $this->assertSame('1,250.50', NumberFormat::amount(1250.5));
    }

    public function test_phase5_period_closing_blocks_posting_and_reopen_allows(): void
    {
        $closingService = app(PeriodClosingService::class);
        $closing = $closingService->close('day', '2026-04-10', '2026-04-10', null, 'إقفال اختبار E2E');

        try {
            JournalEntryService::create([
                'entryDate'   => '2026-04-10',
                'description' => 'قيد داخل فترة مقفلة',
                'status'      => 'posted',
                'lines'       => [
                    [
                        'accountID'   => $this->boxAccountId,
                        'debit'       => 100, 'credit' => 0,
                        'localDebit'  => 100, 'localCredit' => 0,
                        'exchangRate' => 1, 'coinsID' => $this->coinId,
                    ],
                    [
                        'accountID'   => $this->revenueAccountId,
                        'debit'       => 0, 'credit' => 100,
                        'localDebit'  => 0, 'localCredit' => 100,
                        'exchangRate' => 1, 'coinsID' => $this->coinId,
                    ],
                ],
            ]);
            $this->fail('يجب منع الترحيل داخل الفترة المقفلة.');
        } catch (PeriodClosedException) {
            $this->assertTrue(true);
        }

        // إعادة الفتح تسمح بالترحيل
        $closingService->reopen((int) $closing['id'], null, 'إعادة فتح للاختبار');

        $entryId = JournalEntryService::create([
            'entryDate'   => '2026-04-10',
            'description' => 'قيد بعد إعادة الفتح',
            'status'      => 'posted',
            'lines'       => [
                [
                    'accountID'   => $this->boxAccountId,
                    'debit'       => 100, 'credit' => 0,
                    'localDebit'  => 100, 'localCredit' => 0,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
                [
                    'accountID'   => $this->revenueAccountId,
                    'debit'       => 0, 'credit' => 100,
                    'localDebit'  => 0, 'localCredit' => 100,
                    'exchangRate' => 1, 'coinsID' => $this->coinId,
                ],
            ],
        ]);
        $this->assertGreaterThan(0, $entryId);
    }

    public function test_phase6_sync_preflight_dry_run_upsert_and_outbox(): void
    {
        $sync = app(SyncDumpService::class);
        $outbox = app(SyncOutboxService::class);

        // 1) Preflight يكتشف اختلاف المخطط بلا كتابة
        $bad = $sync->preflight([
            ['name' => 'coins', 'columns' => ['coinsID', 'nonexistent_col']],
        ]);
        $this->assertFalse($bad['ok']);
        $this->assertNotEmpty($bad['errors']);

        // Preflight ينجح مع الأعمدة المطابقة
        $coinCols = array_column(DB::select('SHOW COLUMNS FROM `coins`'), 'Field');
        $good = $sync->preflight([
            ['name' => 'coins', 'columns' => $coinCols],
        ]);
        $this->assertTrue($good['ok']);

        // 2) Upsert تفاضلي: dry-run أولاً (لا يكتب)، ثم تنفيذ فعلي
        $dry = $sync->upsertBatch(
            'coins',
            ['coinsID', 'coinsName', 'coinsCode', 'coinsExchangeRate', 'coinsSystem', 'is_active'],
            [
                [$this->coinId, 'ريال يمني محدث', 'YER', 1, 1, 1],
                [99999, 'دولار أمريكي', 'USD', 530, 0, 1],
            ],
            true
        );
        $this->assertTrue($dry['dry_run']);
        $this->assertSame(1, $dry['would_update']);
        $this->assertSame(1, $dry['would_insert']);
        $this->assertFalse(DB::table('coins')->where('coinsID', 99999)->exists());

        $real = $sync->upsertBatch(
            'coins',
            ['coinsID', 'coinsName', 'coinsCode', 'coinsExchangeRate', 'coinsSystem', 'is_active'],
            [
                [$this->coinId, 'ريال يمني محدث', 'YER', 1, 1, 1],
                [99999, 'دولار أمريكي', 'USD', 530, 0, 1],
            ],
            false
        );
        $this->assertFalse($real['dry_run']);
        $this->assertTrue(DB::table('coins')->where('coinsID', 99999)->exists());
        $this->assertSame('ريال يمني محدث', DB::table('coins')->where('coinsID', $this->coinId)->value('coinsName'));

        // 3) Outbox لتتبع المحذوفات: تسجيل → محاكاة → حذف فعلي → تعليم كمُزامَن
        $outboxId = $outbox->recordDeletion('coins', 99999, ['coinsCode' => 'USD']);
        $pending = $outbox->pendingDeletes('coins');
        $this->assertCount(1, $pending);

        $dryDeleted = $outbox->applyDeletes($pending, true);
        $this->assertSame(1, $dryDeleted);
        $this->assertTrue(DB::table('coins')->where('coinsID', 99999)->exists());

        $realDeleted = $outbox->applyDeletes($pending, false);
        $this->assertSame(1, $realDeleted);
        $this->assertFalse(DB::table('coins')->where('coinsID', 99999)->exists());

        $marked = $outbox->markSynced([$outboxId]);
        $this->assertSame(1, $marked);
        $this->assertCount(0, $outbox->pendingDeletes('coins'));
    }
}

