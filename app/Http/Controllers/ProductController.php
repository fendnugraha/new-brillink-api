<?php

namespace App\Http\Controllers;

use App\Http\Resources\AccountResource;
use App\Models\LogActivity;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $products = Product::when($request->search, function ($query, $search) {
            $query->where('name', 'like', '%'.$search.'%')
                ->orWhere('code', 'like', '%'.$search.'%');
        })
            ->orderBy('name')
            ->paginate(10)->onEachSide(0);

        return new AccountResource($products, true, 'Successfully fetched products');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:160|unique:products,name',
            'category' => 'required|string|max:60',
            'price' => 'required|numeric|min:0',
            'cost' => 'required|numeric|min:0',
            'stock' => 'nullable|integer|min:0',
        ]);

        $initialStock = (int) ($request->input('stock', 0) ?? 0);

        $created = Product::create([
            'code' => Product::newCode($request->category),
            'name' => trim($request->name),
            'category' => $request->category,
            'price' => $request->price,
            'cost' => $request->cost,
            'init_stock' => $initialStock,
            'end_stock' => $initialStock,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil ditambahkan.',
            'product' => $created,
        ], 201);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Product $product)
    {
        // Mode cepat khusus update jumlah stok dari ProductTable
        if ($request->boolean('stock_only')) {
            $request->validate([
                'stock' => 'required|integer',
            ]);

            $oldEndStock = (int) $product->end_stock;
            $targetEndStock = (int) $request->input('stock');

            DB::transaction(function () use ($product, $oldEndStock, $targetEndStock) {
                $productLog = (int) Transaction::where('product_id', $product->id)->sum('quantity');
                $adjustedInitStock = $targetEndStock - $productLog;

                $product->update([
                    'init_stock' => $adjustedInitStock,
                    'end_stock' => $targetEndStock,
                ]);

                if ($oldEndStock !== $targetEndStock && auth()->user()) {
                    LogActivity::create([
                        'user_id' => auth()->id(),
                        'warehouse_id' => auth()->user()->warehouse_id ?? 1,
                        'activity' => 'Updated Product Stock',
                        'description' => 'Stok produk '.$product->name.' diubah dari '.$oldEndStock.' menjadi '.$targetEndStock.' oleh '.auth()->user()->name,
                    ]);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Stok produk berhasil diperbarui.',
                'product' => $product->refresh(),
            ], 200);
        }

        $request->validate([
            'name' => 'required|string|max:160|unique:products,name,'.$product->id,
            'category' => 'required|exists:product_categories,name',
            'cost' => 'required|numeric|min:0',
            'price' => 'required|numeric|gte:cost',
            'is_active' => 'boolean',
            'stock' => 'nullable|integer',
        ], [
            'price.gte' => 'Harga jual tidak boleh lebih kecil dari harga modal.',
        ]);

        DB::transaction(function () use ($request, $product) {
            $updatePayload = [
                'name' => trim($request->name),
                'category' => $request->category,
                'price' => $request->price,
                'cost' => $request->cost,
                'is_active' => $request->boolean('is_active', (bool) $product->is_active),
            ];

            if ($request->has('stock') && $request->input('stock') !== null && $request->input('stock') !== '') {
                $oldEndStock = (int) $product->end_stock;
                $targetEndStock = (int) $request->input('stock');
                $productLog = (int) Transaction::where('product_id', $product->id)->sum('quantity');

                $updatePayload['init_stock'] = $targetEndStock - $productLog;
                $updatePayload['end_stock'] = $targetEndStock;

                if ($oldEndStock !== $targetEndStock && auth()->user()) {
                    LogActivity::create([
                        'user_id' => auth()->id(),
                        'warehouse_id' => auth()->user()->warehouse_id ?? 1,
                        'activity' => 'Updated Product Stock',
                        'description' => 'Stok produk '.$product->name.' diubah dari '.$oldEndStock.' menjadi '.$targetEndStock.' oleh '.auth()->user()->name,
                    ]);
                }
            }

            $product->update($updatePayload);
        });

        return response()->json([
            'success' => true,
            'message' => 'Produk berhasil diperbarui.',
            'product' => $product->refresh(),
        ], 200);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Product $product)
    {
        $transactionsExist = $product->transactions()->exists();
        if ($transactionsExist) {
            return response()->json([
                'success' => false,
                'message' => 'Product cannot be deleted because it has transactions',
            ], 400);
        }

        $product->delete();

        return response()->json([
            'success' => true,
            'message' => 'Product deleted successfully',
        ], 200);
    }

    public function getAllProducts()
    {
        $products = Product::orderBy('name')->get();

        return new AccountResource($products, true, 'Successfully fetched products');
    }

    public function importStockOpname(Request $request)
    {
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:2000',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.stock' => 'required|integer',
            'only_changed' => 'nullable|boolean',
            'note' => 'nullable|string|max:160',
        ]);

        // Deduplikasi jika ada product_id ganda pada file Excel (ambil baris terakhir)
        $itemsByProductId = [];
        foreach ($validated['items'] as $row) {
            $itemsByProductId[(int) $row['product_id']] = (int) $row['stock'];
        }

        $productIds = array_keys($itemsByProductId);
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

        // Hitung akumulasi transaksi per produk dalam 1 query agar bebas N+1
        $txSums = Transaction::whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(quantity) as total_qty')
            ->groupBy('product_id')
            ->pluck('total_qty', 'product_id');

        $updatedCount = 0;
        $unchangedCount = 0;
        $diffSummaries = [];

        DB::transaction(function () use (
            $itemsByProductId,
            $products,
            $txSums,
            $validated,
            &$updatedCount,
            &$unchangedCount,
            &$diffSummaries
        ) {
            foreach ($itemsByProductId as $productId => $targetEndStock) {
                $product = $products->get($productId);
                if (! $product) {
                    continue;
                }

                $oldEndStock = (int) $product->end_stock;
                $productLog = (int) ($txSums[$productId] ?? 0);
                $adjustedInitStock = $targetEndStock - $productLog;

                if ($oldEndStock === $targetEndStock && (int) $product->init_stock === $adjustedInitStock) {
                    $unchangedCount++;
                    continue;
                }

                $product->update([
                    'init_stock' => $adjustedInitStock,
                    'end_stock' => $targetEndStock,
                ]);

                if ($oldEndStock !== $targetEndStock) {
                    $updatedCount++;
                    $diff = $targetEndStock - $oldEndStock;
                    $diffLabel = $diff > 0 ? '+'.$diff : (string) $diff;
                    if (count($diffSummaries) < 8) {
                        $diffSummaries[] = $product->name.' ('.$oldEndStock.' -> '.$targetEndStock.' ['.$diffLabel.'])';
                    }
                } else {
                    $unchangedCount++;
                }
            }

            if ($updatedCount > 0 && auth()->user()) {
                $noteSuffix = ! empty($validated['note']) ? ' | Catatan: '.trim($validated['note']) : '';
                $sampleText = implode(', ', $diffSummaries);
                if ($updatedCount > count($diffSummaries)) {
                    $sampleText .= ', +'.($updatedCount - count($diffSummaries)).' produk lainnya';
                }

                LogActivity::create([
                    'user_id' => auth()->id(),
                    'warehouse_id' => auth()->user()->warehouse_id ?? 1,
                    'activity' => 'Stock Opname Import',
                    'description' => 'Import Stock Opname oleh '.auth()->user()->name.' ('.$updatedCount.' produk berubah): '.$sampleText.$noteSuffix,
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'message' => $updatedCount > 0
                ? 'Stock Opname berhasil disimpan: '.$updatedCount.' produk diperbarui'.($unchangedCount > 0 ? ' ('.$unchangedCount.' produk tetap).' : '.')
                : 'Stock Opname selesai: tidak ada perubahan jumlah stok dari data sistem.',
            'data' => [
                'updated_count' => $updatedCount,
                'unchanged_count' => $unchangedCount,
                'total_processed' => count($itemsByProductId),
            ],
        ], 200);
    }
}
