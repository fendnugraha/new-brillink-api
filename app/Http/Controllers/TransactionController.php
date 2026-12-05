<?php

namespace App\Http\Controllers;

use App\Http\Resources\AccountResource;
use App\Models\Journal;
use App\Models\LogActivity;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TransactionController extends Controller
{
    public string $startDate;
    public string $endDate;

    public function __construct()
    {
        $this->startDate = Carbon::now()->startOfDay();
        $this->endDate = Carbon::now()->endOfDay();
    }
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $transactions = Transaction::with(['product', 'contact'])->orderBy('created_at', 'desc')->paginate(10);

        return new AccountResource($transactions, true, "Successfully fetched transactions");
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'cart' => 'required|array|min:1',
            'transaction_type' => 'required|string',
        ]);

        $user = auth()->user();
        $warehouseId = $user->warehouse_id;
        $userId = $user->id;

        $warehouseStatusCheck = Warehouse::find($warehouseId);
        if ($warehouseStatusCheck && (int) $warehouseStatusCheck->is_open === 0 && $user->role !== 'Super Admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan transaksi. Cabang sedang ditutup.',
            ], 400);
        }

        $invoices = [];

        DB::beginTransaction();
        try {
            foreach ($request->cart as $item) {
                $product = Product::findOrFail($item['id']);
                $qty = abs((int) $item['quantity']);
                $unitPrice = (float) $item['price'];
                $cost = (float) $product->cost;
                $totalPrice = $unitPrice * $qty;
                $modal = $cost * $qty;

                $description = $request->transaction_type == 'Sales' ? 'Penjualan Vcr & Accessories' : 'Pembelian Vcr & Accessories';
                $fee = $totalPrice - $modal;

                // Buat invoice unik per baris item agar 1 Transaction berpasangan 1-ke-1 dengan 1 Journal
                $itemInvoice = Journal::invoice_journal();
                $invoices[] = $itemInvoice;

                $nowWib = Carbon::now('Asia/Jakarta');

                if ($request->transaction_type == 'Sales') {
                    Journal::create([
                        'invoice' => $itemInvoice,
                        'date_issued' => $nowWib,
                        'debt_id' => 9,
                        'cred_id' => 9,
                        'amount' => $modal,
                        'fee_amount' => $fee,
                        'trx_type' => $product->category === 'Voucher & SP' ? 'Voucher & SP' : 'Accessories',
                        'description' => $description.' - '.$product->name.' ('.$qty.'x)',
                        'user_id' => $userId,
                        'warehouse_id' => $warehouseId,
                    ]);
                }

                $sale = new Transaction([
                    'date_issued' => $nowWib,
                    'invoice' => $itemInvoice,
                    'product_id' => $product->id,
                    'quantity' => $request->transaction_type == 'Sales' ? $qty * -1 : $qty,
                    'price' => $request->transaction_type == 'Sales' ? $unitPrice : 0,
                    'cost' => $request->transaction_type == 'Sales' ? $cost : $unitPrice,
                    'transaction_type' => $request->transaction_type,
                    'contact_id' => 1,
                    'warehouse_id' => $warehouseId,
                    'user_id' => $userId,
                ]);
                $sale->save();

                if ($request->transaction_type == 'Sales') {
                    $productLog = (int) Transaction::where('product_id', $product->id)->sum('quantity');
                    $endStock = (int) $product->init_stock + $productLog;

                    $product->update([
                        'sold' => (int) $product->sold + $qty,
                        'end_stock' => $endStock,
                    ]);

                    $whLog = (int) Transaction::where('product_id', $product->id)
                        ->where('warehouse_id', $warehouseId)
                        ->sum('quantity');

                    $warehouseStock = WarehouseStock::where('warehouse_id', $warehouseId)
                        ->where('product_id', $product->id)
                        ->first();

                    if ($warehouseStock) {
                        $warehouseStock->current_stock = (int) $warehouseStock->init_stock + $whLog;
                        $warehouseStock->save();
                    } else {
                        WarehouseStock::create([
                            'warehouse_id' => $warehouseId,
                            'product_id' => $product->id,
                            'init_stock' => 0,
                            'current_stock' => $whLog,
                        ]);
                    }
                } else {
                    Product::updateCostAndStock($product->id, $qty, $qty, $unitPrice, $warehouseId);
                }
            }

            DB::commit();

            $invoiceSummary = implode(', ', $invoices);

            return response()->json([
                'success' => true,
                'message' => $request->transaction_type == 'Sales'
                    ? 'Penjualan Vcr & Accessories berhasil disimpan, invoice: '.$invoiceSummary
                    : 'Pembelian Vcr & Accessories berhasil disimpan, invoice: '.$invoiceSummary,
                'invoice' => $invoices[0] ?? null,
                'invoices' => $invoices,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan transaksi penjualan.',
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $transaction = Transaction::with('product')->find($id);

        if (! $transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        }

        $user = auth()->user();
        $warehouseStatusCheck = Warehouse::find($transaction->warehouse_id);
        if ($warehouseStatusCheck && (int) $warehouseStatusCheck->is_open === 0 && $user?->role !== 'Super Admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus penjualan. Cabang sedang ditutup.',
            ], 400);
        }

        $issued = Carbon::parse($transaction->date_issued);
        $todayWib = Carbon::now('Asia/Jakarta')->toDateString();
        $isTodayTx = $issued->toDateString() === $todayWib
            || $issued->copy()->timezone('Asia/Jakarta')->toDateString() === $todayWib
            || $issued->isToday();

        if (! $isTodayTx && $user?->role !== 'Super Admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus penjualan. Transaksi tanggal sebelumnya hanya dapat dihapus oleh Super Admin.',
            ], 400);
        }

        DB::beginTransaction();
        try {
            $product = $transaction->product ?? Product::find($transaction->product_id);
            $productName = $product?->name ?? 'Produk #'.$transaction->product_id;
            $qtyAbs = abs((int) $transaction->quantity);

            // Cari jurnal yang persis berpasangan dengan item ini (aman walau data lama berbagi 1 invoice multi-item)
            if ($transaction->invoice) {
                $expectedAmount = (int) round(((float) $transaction->cost) * $qtyAbs);
                $expectedFee = (int) round((((float) $transaction->price) - ((float) $transaction->cost)) * $qtyAbs);
                $expectedTrxType = ($product?->category === 'Voucher & SP') ? 'Voucher & SP' : 'Accessories';

                $journalCandidates = Journal::where('invoice', $transaction->invoice)
                    ->where('warehouse_id', $transaction->warehouse_id)
                    ->get();

                $matchedJournal = $journalCandidates->first(function ($j) use ($expectedAmount, $expectedFee, $expectedTrxType) {
                    return (int) round((float) $j->amount) === $expectedAmount
                        && (int) round((float) $j->fee_amount) === $expectedFee
                        && $j->trx_type === $expectedTrxType;
                }) ?? $journalCandidates->first(function ($j) use ($expectedAmount, $expectedTrxType) {
                    return (int) round((float) $j->amount) === $expectedAmount
                        && $j->trx_type === $expectedTrxType;
                }) ?? ($journalCandidates->count() === 1
                    ? $journalCandidates->first()
                    : Journal::where('invoice', $transaction->invoice)->first());

                if ($matchedJournal) {
                    $matchedJournal->delete();
                }
            }

            $transaction->delete();

            // Sinkronisasi ulang stok produk & stok cabang setelah transaksi dihapus
            if ($product) {
                $productLog = (int) Transaction::where('product_id', $product->id)->sum('quantity');
                $endStock = (int) $product->init_stock + $productLog;
                $updatedSold = $transaction->transaction_type === 'Sales'
                    ? max(0, (int) $product->sold - $qtyAbs)
                    : (int) $product->sold;

                $product->update([
                    'end_stock' => $endStock,
                    'sold' => $updatedSold,
                ]);

                $warehouseStock = WarehouseStock::where('warehouse_id', $transaction->warehouse_id)
                    ->where('product_id', $product->id)
                    ->first();

                if ($warehouseStock) {
                    $whLog = (int) Transaction::where('product_id', $product->id)
                        ->where('warehouse_id', $transaction->warehouse_id)
                        ->sum('quantity');
                    $warehouseStock->current_stock = (int) $warehouseStock->init_stock + $whLog;
                    $warehouseStock->save();
                }
            }

            // Jika transaksi backdate dihapus oleh Super Admin, perbarui saldo historis
            if ($issued->lt(Carbon::now()->startOfDay())) {
                Journal::_updateBalancesDirectly($issued->toDateString());
            }

            LogActivity::create([
                'user_id' => $user->id,
                'warehouse_id' => $transaction->warehouse_id,
                'activity' => 'Deleted Transaction',
                'description' => 'Deleted Transaction with ID: '.$transaction->id.' (Invoice: '.$transaction->invoice.') by '.$user->name.' ('.$productName.' with quantity: '.$qtyAbs.')',
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Transaksi penjualan berhasil dihapus dan stok telah dikembalikan.',
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus transaksi penjualan.',
            ], 500);
        }
    }

    public function getTrxVcr($warehouse, $startDate, $endDate)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $transactions = Transaction::with('product')
            ->selectRaw('product_id, SUM(quantity) as quantity, SUM(quantity*cost) as total_cost, SUM(quantity*price) as total_price, SUM(quantity*price - quantity*cost) as total_fee')
            ->where('invoice', 'like', 'JR.BK%')
            ->where('transaction_type', 'Sales')
            // ->whereHas('product', function ($query) {
            //     $query->where('category', 'Voucher & SP');
            // })
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where(function ($query) use ($warehouse) {
                if ($warehouse === "all") {
                    $query;
                } else {
                    $query->where('warehouse_id', $warehouse);
                }
            })
            ->groupBy('product_id')
            ->get();

        return new AccountResource($transactions, true, "Successfully fetched transactions");
    }

    public function getTrxByWarehouse($warehouse, $startDate, $endDate, Request $request)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $transactions = Transaction::with(['product', 'contact'])
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where(function ($query) use ($request) {
                if ($request->search) {
                    $query->where('invoice', 'like', '%' . $request->search . '%')
                        ->orWhereHas('product', function ($query) use ($request) {
                            $query->where('name', 'like', '%' . $request->search . '%');
                        });
                } else {
                    $query;
                }
            })
            ->where(function ($query) use ($warehouse) {
                if ($warehouse === "all") {
                    $query;
                } else {
                    $query->where('warehouse_id', $warehouse);
                }
            })
            ->orderBy('created_at', 'desc')
            ->paginate(10);

        return new AccountResource($transactions, true, "Successfully fetched transactions");
    }

    public function getTxbyWarehouse($warehouse, $startDate, $endDate)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        // 1. Ambil data detail transaksi penjualan
        $transactions = Transaction::with(['product', 'contact'])
            ->where('transaction_type', 'Sales')
            ->whereBetween('date_issued', [$startDate, $endDate])
            // Menggunakan when() jauh lebih bersih dibanding if-else manual di dalam closure
            ->when($warehouse !== 'all', function ($query) use ($warehouse) {
                return $query->where('warehouse_id', $warehouse);
            })
            ->orderBy('date_issued', 'desc')
            ->get();

        // 2. Ambil data agregat / rangkuman produk
        $txGrouped = Transaction::with('product')
            ->selectRaw('product_id, SUM(quantity) as quantity, SUM(quantity*cost) as total_cost, SUM(quantity*price) as total_price, SUM(quantity*price - quantity*cost) as total_fee')
            ->where('invoice', 'like', 'JR.BK%')
            ->where('transaction_type', 'Sales')
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->when($warehouse !== 'all', function ($query) use ($warehouse) {
                return $query->where('warehouse_id', $warehouse);
            })
            ->groupBy('product_id')
            ->get();

        // 3. KUNCI PERBAIKAN: Bungkus ke dalam array response yang terstruktur
        $responseData = [
            'list' => $transactions,
            'summary' => $txGrouped
        ];

        // Kirim $responseData ke Resource kamu
        return new AccountResource($responseData, true, "Successfully fetched transactions");
    }
}
