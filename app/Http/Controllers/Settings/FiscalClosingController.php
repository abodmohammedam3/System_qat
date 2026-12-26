<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\Accounting\PeriodClosingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FiscalClosingController extends Controller
{
    public function __construct(private readonly PeriodClosingService $service)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'ok'    => true,
            'data'  => $this->service->list(),
            'types' => PeriodClosingService::TYPES,
        ]);
    }

    public function close(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type'         => 'required|in:day,week,month,year',
            'period_start' => 'required|date_format:Y-m-d',
            'period_end'   => 'required|date_format:Y-m-d|after_or_equal:period_start',
            'notes'        => 'nullable|string|max:1000',
        ]);

        try {
            $closing = $this->service->close(
                $data['type'],
                $data['period_start'],
                $data['period_end'],
                $request->user()?->id,
                $data['notes'] ?? null
            );
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'data' => $closing, 'message' => 'تم إقفال الفترة بنجاح.']);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $closing = $this->service->reopen($id, $request->user()?->id, $data['notes'] ?? null);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'data' => $closing, 'message' => 'تمت إعادة فتح الفترة.']);
    }
}
