<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Accounting\Coin;
use App\Models\Accounting\JournalEntry;
use App\Models\Accounting\JournalEntryLine;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalEntryController extends Controller
{
    private const PER_PAGE = 10;

    // ══════════════════════════════════════════════════════════
    //  Endpoints
    // ══════════════════════════════════════════════════════════

    public function index(): View
    {
        return view('operation.accounting.journalEntries.index');
    }

    public function list(Request $request): JsonResponse
    {
        $page     = max(1, (int) $request->input('page', 1));
        $search   = trim((string) $request->input('search', ''));
        $dateFrom = trim((string) $request->input('date_from', ''));
        $dateTo   = trim((string) $request->input('date_to', ''));
        $docType  = trim((string) $request->input('doc_type', ''));

        $filteredQuery = $this->buildFilteredQuery($search, $dateFrom, $dateTo, $docType);

        // ─── العدد والتقسيم ───
        $total    = (clone $filteredQuery)->count();
        $lastPage = max(1, (int) ceil($total / self::PER_PAGE));
        $page     = min($page, $lastPage);

        $entries = (clone $filteredQuery)
            ->select([
                'entryID',
                'entryNo',
                'entryDate',
                'docType',
                'docNumber',
                'description2',
                'totalAmount',
            ])
            ->with([
                'lines:entryLineID,entryID,localDebit,localCredit',
            ])
            ->orderByDesc('entryDate')
            ->orderByDesc('entryID')
            ->skip(($page - 1) * self::PER_PAGE)
            ->take(self::PER_PAGE)
            ->get();

        // ─── إجماليات جميع القيود المطابقة للفلاتر ───
        $matchingIdsSubquery = (clone $filteredQuery)->select('entryID');

        $totalsRow = $total > 0
            ? JournalEntryLine::query()
                ->whereIn('entryID', $matchingIdsSubquery)
                ->selectRaw('COALESCE(SUM(localDebit), 0) as total_debit, COALESCE(SUM(localCredit), 0) as total_credit')
                ->first()
            : null;

        // ─── بناء الصفوف ───
        $rows = $entries->map(function (JournalEntry $entry): array {
            return [
                'id'          => (int) $entry->entryID,
                'entryNo'     => (int) $entry->entryNo,
                'entryDate'   => $entry->entryDate?->format('Y-m-d') ?? '',
                'docType'     => $entry->docType ?? '',
                'docNumber'   => $entry->docNumber ?? '',
                'description' => $entry->description2 ?? '',
                'debit'       => (float) $entry->lines->sum('localDebit'),
                'credit'      => (float) $entry->lines->sum('localCredit'),
            ];
        })->values()->all();

        return $this->ok([
            'rows'       => $rows,
            'totals'     => [
                'debit'  => (float) ($totalsRow?->total_debit ?? 0),
                'credit' => (float) ($totalsRow?->total_credit ?? 0),
            ],
            'pagination' => [
                'current_page' => $page,
                'last_page'    => $lastPage,
                'per_page'     => self::PER_PAGE,
                'total'        => $total,
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        if ($id <= 0) {
            return $this->fail('معرّف القيد غير صالح.', 422);
        }

        try {
            $entry = JournalEntry::query()
                ->with([
                    'lines.account:accountID,accCode,accName',
                ])
                ->findOrFail($id);
        } catch (ModelNotFoundException) {
            return $this->fail('القيد غير موجود.', 404);
        }

        $currencyIds = $entry->lines
            ->pluck('coinsID')
            ->filter(fn ($coinId) => ! empty($coinId))
            ->map(fn ($coinId) => (int) $coinId)
            ->unique()
            ->values()
            ->all();

        $currencies = ! empty($currencyIds)
            ? Coin::query()
                ->whereIn('coinsID', $currencyIds)
                ->pluck('coinsCode', 'coinsID')
            : collect();

        return $this->ok([
            'entry' => [
                'id'          => (int) $entry->entryID,
                'entryNo'     => (int) $entry->entryNo,
                'entryDate'   => $entry->entryDate?->format('Y-m-d') ?? '',
                'docType'     => $entry->docType ?? '',
                'docNumber'   => $entry->docNumber ?? '',
                'description' => $entry->description2 ?? '',
                'totalAmount' => (float) $entry->totalAmount,
                'lines'       => $entry->lines->map(function ($line) use ($currencies): array {
                    $coinId = (int) ($line->coinsID ?? 0);

                    return [
                        'id'           => (int) $line->entryLineID,
                        'accountID'    => (int) $line->accountID,
                        'accountCode'  => $line->account?->accCode ?? '',
                        'accountName'  => $line->account?->accName ?? '',
                        'currencyCode' => $coinId > 0 ? ($currencies[$coinId] ?? '—') : '—',
                        'exchangRate'  => (float) $line->exchangRate,
                        'debit'        => (float) $line->debit,
                        'credit'       => (float) $line->credit,
                        'localDebit'   => (float) $line->localDebit,
                        'localCredit'  => (float) $line->localCredit,
                        'description'  => $line->description2 ?? '',
                    ];
                })->values()->all(),
            ],
        ]);
    }

    // ══════════════════════════════════════════════════════════
    //  Helpers
    // ══════════════════════════════════════════════════════════

    private function buildFilteredQuery(
        string $search,
        string $dateFrom,
        string $dateTo,
        string $docType
    ): Builder {
        $query = JournalEntry::query();

        if ($search !== '') {
            $escapedSearch = addcslashes($search, '%_\\');
            $pattern       = "%{$escapedSearch}%";

            $query->where(function (Builder $q) use ($search, $pattern): void {
                if (ctype_digit($search)) {
                    $q->where('entryNo', (int) $search)
                      ->orWhere('entryNo', 'like', $pattern);
                } else {
                    $q->where('entryNo', 'like', $pattern);
                }

                $q->orWhere('description2', 'like', $pattern)
                  ->orWhere('docNumber', 'like', $pattern)
                  ->orWhere('docType', 'like', $pattern);
            });
        }

        if ($dateFrom !== '') {
            $query->whereDate('entryDate', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->whereDate('entryDate', '<=', $dateTo);
        }

        if ($docType !== '') {
            $query->where('docType', $docType);
        }

        return $query;
    }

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
