<?php

namespace App\Http\Controllers\Operation\ReceiptVoucher;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operation\ReceiptVoucher\StoreReceiptVoucherRequest;
use App\Http\Requests\Operation\ReceiptVoucher\UpdateReceiptVoucherRequest;
use App\Models\Accounting\ReceiptVoucher;
use App\Services\AccountBalanceService;
use App\Services\ReceiptVoucherService;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ReceiptVoucherApiController extends Controller
{
    // ═══════════════════════════════════════════════════════════
    // NUMBER
    // ═══════════════════════════════════════════════════════════

    public function nextNumber(): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.view')
        );

        try {
            return $this->ok([
                'nextNumber' => ReceiptVoucherService::generateNextVoucherNumber(),
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // LIST
    // ═══════════════════════════════════════════════════════════

    public function list(Request $request): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.view')
        );

        try {
            $search = trim((string) $request->input('search', ''));

            // لا نتائج بلا فلتر بحث (حماية الأداء)
            if ($search === '') {
                return $this->ok([
                    'rows' => [],
                    'meta' => ['requires_filter' => true, 'message' => 'أدخل كلمة للبحث: رقم السند أو اسم العميل أو الصندوق.'],
                ]);
            }

            $vouchers = ReceiptVoucherService::getList($search);

            $rows = $vouchers->map(
                fn (ReceiptVoucher $voucher) => $this->formatVoucherRow($voucher)
            );

            return $this->ok(['rows' => $rows]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // SHOW
    // ═══════════════════════════════════════════════════════════

    public function show(int $id): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.view')
        );

        try {
            $voucher = ReceiptVoucherService::findForShow($id);

            if (! $voucher) {
                return $this->fail('السند غير موجود.', 404);
            }

            $creditBalance = AccountBalanceService::getBalanceAroundEntry(
                (int) $voucher->creditAccountID,
                $voucher->entry?->entryNo
            );

            $debitBalance = AccountBalanceService::getBalance(
                (int) $voucher->debitAccountID
            );

            return $this->ok([
                'voucher' => $this->formatVoucherDetail(
                    $voucher,
                    $creditBalance,
                    $debitBalance
                ),
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // STORE
    // ═══════════════════════════════════════════════════════════

    public function store(StoreReceiptVoucherRequest $request): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.create')
        );

        try {
            $data = $request->validated();
            $data['voucherDate'] = $data['voucherDate'] ?? now()->toDateString();

            $voucher = ReceiptVoucherService::create($data);

            return $this->ok([
                'message'       => 'تم حفظ السند بنجاح',
                'voucherID'     => $voucher->receiptID,
                'voucherNumber' => $voucher->voucherNumber,
                'entryID'       => $voucher->entryID,
                'isPosted'      => (bool) $voucher->is_posted,
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // UPDATE
    // ═══════════════════════════════════════════════════════════

    public function update(UpdateReceiptVoucherRequest $request, int $id): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.update')
        );

        try {
            $data = $request->validated();

            // لا نستبدل تاريخ السند بتاريخ اليوم إذا لم يُرسل في الطلب
            if (! array_key_exists('voucherDate', $data) || blank($data['voucherDate'])) {
                unset($data['voucherDate']);
            }

            $voucher = ReceiptVoucherService::update($id, $data);

            return $this->ok([
                'message'       => 'تم تعديل السند بنجاح',
                'voucherID'     => $voucher->receiptID,
                'voucherNumber' => $voucher->voucherNumber,
                'entryID'       => $voucher->entryID,
                'isPosted'      => (bool) $voucher->is_posted,
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // DESTROY
    // ═══════════════════════════════════════════════════════════

    public function destroy(int $id): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.delete')
        );

        try {
            ReceiptVoucherService::delete($id);

            return $this->ok([
                'message' => 'تم حذف السند بنجاح',
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // CURRENCIES
    // ═══════════════════════════════════════════════════════════

    public function currencies(): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.view')
        );

        try {
            $currencies = ReceiptVoucherService::getCurrencies();

            return $this->ok([
                'rows' => $currencies->map(
                    fn ($currency) => [
                        'id'           => $currency->coinsID,
                        'name'         => $currency->coinsName,
                        'code'         => $currency->coinsCode,
                        'exchangeRate' => (float) $currency->coinsExchangeRate,
                    ]
                ),
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // PICKER
    // ═══════════════════════════════════════════════════════════

    public function picker(Request $request): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.view')
        );

        try {
            $type = (string) $request->input('type', 'customer');
            $search = trim((string) $request->input('search', ''));
            $coinsID = $request->input('coinsID');

            $result = ReceiptVoucherService::getPickerData(
                $type,
                $search,
                $coinsID
            );

            if (! empty($result['error'])) {
                return $this->fail(
                    (string) ($result['message'] ?? 'تعذر تحميل البيانات.'),
                    422
                );
            }

            return $this->ok([
                'type' => $result['type'],
                'rows' => $result['rows'],
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // POST — ترحيل
    // ═══════════════════════════════════════════════════════════

    public function post(int $id): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.post')
        );

        try {
            $voucher = ReceiptVoucherService::post($id);

            return $this->ok([
                'message'  => 'تم ترحيل السند بنجاح',
                'entryID'  => $voucher->entryID,
                'isPosted' => (bool) $voucher->is_posted,
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // UNPOST — إلغاء الترحيل
    // ═══════════════════════════════════════════════════════════

    public function unpost(int $id): JsonResponse
    {
        Permissions::authorize(
            config('permissions.receipt_vouchers.unpost')
        );

        try {
            $voucher = ReceiptVoucherService::unpost($id);

            return $this->ok([
                'message'  => 'تم إلغاء ترحيل السند بنجاح',
                'isPosted' => (bool) $voucher->is_posted,
            ]);
        } catch (\Throwable $e) {
            return $this->handleException($e);
        }
    }

    // ═══════════════════════════════════════════════════════════
    // FORMATTERS & HELPERS
    // ═══════════════════════════════════════════════════════════

    private function formatVoucherRow(ReceiptVoucher $voucher): array
    {
        return [
            'id'                => $voucher->receiptID,
            'voucherNumber'     => $voucher->voucherNumber,
            'voucherDate'       => $voucher->voucherDate?->format('Y-m-d'),
            'creditAccountID'   => $voucher->creditAccountID,
            'creditAccountCode' => $voucher->creditAccount->accCode ?? '',
            'creditAccountName' => $voucher->creditAccount->accName ?? '',
            'debitAccountID'    => $voucher->debitAccountID,
            'debitAccountCode'  => $voucher->debitAccount->accCode ?? '',
            'debitAccountName'  => $voucher->debitAccount->accName ?? '',
            'entryID'           => $voucher->entryID,
            'amount'            => (float) $voucher->amount,
            'currencyID'        => $voucher->coinsID,
            'currencyCode'      => $voucher->currency->coinsCode ?? '',
            'localAmount'       => (float) $voucher->localAmount,
            'paymentMethod'     => (int) $voucher->paymentMethod,
            'notes'             => $voucher->notes,
            'isPosted'          => (bool) $voucher->is_posted,
            'postedAt'          => optional($voucher->posted_at)->format('Y-m-d H:i'),
            'postedBy'          => $voucher->posted_by,
            'postedByName'      => $voucher->poster->name ?? null,
        ];
    }

    private function formatVoucherDetail(
        ReceiptVoucher $voucher,
        array $creditBalance,
        mixed $debitBalance
    ): array {
        return array_merge($this->formatVoucherRow($voucher), [
            'creditNature'        => (int) ($creditBalance['nature'] ?? 0),
            'creditBalanceBefore' => $creditBalance['before'] ?? 0,
            'creditBalanceAfter'  => $creditBalance['after'] ?? 0,
            'debitBalance'        => $debitBalance,
            'currencyName'        => $voucher->currency->coinsName ?? '',
            'exchangeRate'        => (float) $voucher->exchangeRate,
            'chequeNumber'        => $voucher->chequeNumber,
            'createdBy'           => $voucher->created_by,
            'createdByName'       => $voucher->creator->name ?? null,
            'updatedBy'           => $voucher->updated_by,
            'updatedByName'       => $voucher->updater->name ?? null,
        ]);
    }

    private function ok(array $data = [], int $status = 200): JsonResponse
    {
        return response()->json(
            array_merge(['success' => true], $data),
            $status
        );
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }

    private function handleException(\Throwable $e): JsonResponse
    {
        if ($e instanceof ModelNotFoundException) {
            return $this->fail('السجل غير موجود.', 404);
        }

        if ($e instanceof ValidationException) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors'  => $e->errors(),
            ], 422);
        }

        if ($e instanceof \RuntimeException || $e instanceof \DomainException) {
            return $this->fail($e->getMessage(), 422);
        }

        Log::error(
            'ReceiptVoucherApiController unexpected error.',
            [
                'error' => $e->getMessage(),
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
            ]
        );

        return $this->fail(
            'حدث خطأ غير متوقع. يرجى المحاولة مرة أخرى.',
            500
        );
    }
}
