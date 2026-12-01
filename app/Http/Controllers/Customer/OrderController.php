<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Order;
use App\Services\MidtransService;
use App\Services\OrderPricingService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    /** Kolom internal yang tidak perlu (dan tidak boleh) terlihat oleh pelanggan. */
    private const DISEMBUNYIKAN = ['cancelled_by', 'midtrans_order_id'];

    public function __construct(
        protected OrderPricingService $pricingService,
        protected MidtransService $midtransService,
    ) {}

    public function store(Request $request)
    {
        $data = $request->validate([
            'table_token' => ['required', 'string'],
            'session_token' => ['required', 'string', 'min:20', 'max:64'],
            'customer_name' => ['required', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.menu_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:99'],
            'items.*.option_value_ids' => ['nullable', 'array', 'max:30'],
            'items.*.option_value_ids.*' => ['integer'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
        ]);

        $table = DiningTable::where('table_token', $data['table_token'])
            ->where('is_active', true)
            ->firstOrFail();

        $order = $this->pricingService->createOrder(
            $table,
            $data['session_token'],
            $data['customer_name'],
            $data['items'],
        );

        // Kalau Midtrans gagal dihubungi, hapus order yang baru dibuat supaya tidak ada order tanpa
        // token pembayaran yang menggantung, lalu beri tahu pelanggan agar mencoba lagi.
        try {
            $snapToken = $this->midtransService->createSnapToken($order);
        } catch (\Throwable $e) {
            report($e);
            $order->delete();
            abort(502, 'Layanan pembayaran sedang bermasalah. Silakan coba lagi sebentar lagi.');
        }

        $order->update(['snap_token' => $snapToken]);

        return response()->json([
            'order_id' => $order->id,
            'total_price' => $order->total_price,
            'snap_token' => $snapToken,
        ], 201);
    }

    public function index(Request $request)
    {
        $request->validate(['session_token' => ['required', 'string']]);

        return Order::where('session_token', $request->session_token)
            ->with('items.options')
            ->latest()
            ->get()
            ->each(fn ($order) => $order->makeHidden(self::DISEMBUNYIKAN));
    }

    public function show(Request $request, Order $order)
    {
        $request->validate(['session_token' => ['required', 'string']]);

        abort_unless($order->session_token === $request->session_token, 403);

        return $order->load('items.options')->makeHidden(self::DISEMBUNYIKAN);
    }
}
