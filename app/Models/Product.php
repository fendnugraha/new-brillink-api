<?php

namespace App\Models;

use App\Models\ProductCategory;
use App\Models\Transaction;
use App\Models\WarehouseStock;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Product extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function category()
    {
        return $this->belongsTo(ProductCategory::class);
    }

    public static function newCode($category)
    {
        $categoryModel = ProductCategory::where('name', $category)->first();
        $prefix = $categoryModel?->prefix
            ?: strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $category) ?: 'PRD', 0, 3));

        $prefixLen = strlen($prefix);
        $existingCodes = Product::where('code', 'like', $prefix.'%')
            ->pluck('code');

        $maxNum = 0;
        foreach ($existingCodes as $code) {
            $suffix = substr((string) $code, $prefixLen);
            if (is_numeric($suffix)) {
                $maxNum = max($maxNum, (int) $suffix);
            }
        }

        $kd = $maxNum + 1;

        return $prefix.\sprintf('%04d', $kd);
    }

    public static function updateStock($id, $newQty, $warehouse_id)
    {
        $product = Product::find($id);
        if (! $product) {
            return false;
        }
        $product_log = (int) Transaction::where('product_id', $product->id)->sum('quantity');
        $end_Stock = (int) $product->init_stock + $product_log;
        Product::where('id', $product->id)->update([
            'end_stock' => $end_Stock,
        ]);

        $updateWarehouseStock = WarehouseStock::where('warehouse_id', $warehouse_id)->where('product_id', $product->id)->first();
        if ($updateWarehouseStock) {
            $updateWarehouseStock->current_stock += $newQty;
            $updateWarehouseStock->save();
        } else {
            $warehouseStock = new WarehouseStock();
            $warehouseStock->warehouse_id = $warehouse_id;
            $warehouseStock->product_id = $product->id;
            $warehouseStock->current_stock = $newQty;
            $warehouseStock->save();
        }

        return true;
    }

    public static function updateCost($id, $condition = [])
    {
        $product = Product::find($id);

        if (!$product) {
            return false; // Exit if the product does not exist
        }

        $transaction = Transaction::select(
            'product_id',
            DB::raw('SUM(cost * quantity) as totalCost'),
            DB::raw('SUM(quantity) as totalQuantity')
        )
            ->where('product_id', $product->id)
            ->where('transaction_type', 'Purchase')
            ->when(!empty($condition), function ($query) use ($condition) {
                $query->where($condition);
            })
            ->groupBy('product_id')
            ->first();

        if (!$transaction || $transaction->totalQuantity == 0) {
            // No transactions or zero quantity
            Product::where('id', $product->id)->update([
                'cost' => 0, // Set cost to 0 or leave unchanged based on requirements
            ]);
            return false;
        }

        // Calculate new cost
        $newCost = $transaction->totalCost / $transaction->totalQuantity;

        // Update the product's cost
        Product::where('id', $product->id)->update([
            'cost' => $newCost,
        ]);

        return true;
    }


    public static function updateCostAndStock($id, $newQty, $newStock, $newCost, $warehouse_id)
    {
        $product = Product::find($id);

        $initial_stock = (int) $product->end_stock;
        $initial_cost = (float) $product->cost;
        $initTotal = $initial_stock * $initial_cost;

        $newTotal = $newStock * $newCost;
        $totalDenominator = $initial_stock + $newStock;

        $updatedCost = $totalDenominator > 0 ? ($initTotal + $newTotal) / $totalDenominator : $newCost;

        $product_log = (int) Transaction::where('product_id', $product->id)->sum('quantity');
        $end_Stock = (int) $product->init_stock + $product_log;
        Product::where('id', $product->id)->update([
            'end_stock' => $end_Stock,
            'cost' => $updatedCost,
        ]);

        $updateWarehouseStock = WarehouseStock::where('warehouse_id', $warehouse_id)->where('product_id', $product->id)->first();
        if ($updateWarehouseStock) {
            $updateWarehouseStock->current_stock += $newQty;
            $updateWarehouseStock->save();
        } else {
            $warehouseStock = new WarehouseStock();
            $warehouseStock->warehouse_id = $warehouse_id;
            $warehouseStock->product_id = $product->id;
            $warehouseStock->init_stock = 0;
            $warehouseStock->current_stock = $newQty;
            $warehouseStock->save();
        }

        return $data = [
            'updatedCost' => $updatedCost,
            'end_Stock' => $end_Stock
        ];
    }
}
