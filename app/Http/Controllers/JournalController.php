<?php

namespace App\Http\Controllers;

use App\Http\Resources\AccountResource;
use App\Models\AccountBalance;
use App\Models\AccountLimit;
use App\Models\ChartOfAccount;
use App\Models\Employee;
use App\Models\Journal;
use App\Models\LogActivity;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Notifications\SendPushNotification;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

// use Kreait\Firebase\Messaging\CloudMessage;

class JournalController extends Controller
{
    public string $startDate;

    public string $endDate;

    /**
     * Display a listing of the resource.
     */
    public function __construct()
    {
        $this->startDate = Carbon::now()->startOfDay();
        $this->endDate = Carbon::now()->endOfDay();
    }

    public function index()
    {
        $journals = Journal::with(['debt', 'cred'])->orderBy('created_at', 'desc')->paginate(10, ['*'], 'journalPage')->onEachSide(0)->withQueryString();

        return new AccountResource($journals, true, 'Successfully fetched journals');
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
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $journal = Journal::with(['debt', 'cred'])->find($id);

        return new AccountResource($journal, true, 'Successfully fetched journal');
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
        $request->validate([
            'cred_id' => 'required|exists:chart_of_accounts,id',
            'debt_id' => 'required|exists:chart_of_accounts,id',
            'amount' => 'required|numeric|min:1',
            'fee_amount' => 'required|numeric|min:0',
            'description' => 'max:255',
        ]);

        $journal = Journal::findOrFail($id); // Better to fail gracefully
        $log = new LogActivity;
        $isAmountChanged = $journal->amount != $request->amount;
        $isFeeAmountChanged = $journal->fee_amount != $request->fee_amount;

        if (auth()->user()->role !== 'Super Admin') {
            if (Carbon::parse($journal->date_issued)->lt(Carbon::now()->startOfDay())) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal mengubah journal. Tanggal journal tidak boleh lebih kecil dari tanggal sekarang.',
                ], 400);
            }
        }

        DB::beginTransaction();
        try {
            $oldAmount = $journal->amount;
            $oldFeeAmount = $journal->fee_amount;

            $journal->update($request->all());

            $descriptionParts = [];
            if ($isAmountChanged) {
                $oldAmountFormatted = number_format($oldAmount, 0, ',', '.');
                $newAmountFormatted = number_format($request->amount, 0, ',', '.');
                $descriptionParts[] = "Amount changed from Rp $oldAmountFormatted to Rp $newAmountFormatted.";
            }
            if ($isFeeAmountChanged) {
                $oldFeeFormatted = number_format($oldFeeAmount, 0, ',', '.');
                $newFeeFormatted = number_format($request->fee_amount, 0, ',', '.');
                $descriptionParts[] = "Fee amount changed from Rp $oldFeeFormatted to Rp $newFeeFormatted.";
            }

            if ($isAmountChanged || $isFeeAmountChanged) {
                $log->create([
                    'user_id' => auth()->id(),
                    'warehouse_id' => $journal->warehouse_id,
                    'activity' => 'Updated Journal',
                    'description' => 'ID: '.$journal->id.'. '.implode(' ', $descriptionParts),
                ]);
            }

            if ($journal->date_issued) {
                try {
                    $dateIssued = Carbon::parse($journal->date_issued);

                    if ($dateIssued->lt(Carbon::now()->startOfDay())) {
                        $this->_updateBalancesDirectly($dateIssued);
                    }
                } catch (\Exception $e) {
                    Log::warning("Invalid date_issued format: {$journal->date_issued}");
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update journal',
            ]);
        }

        return new AccountResource($journal, true, 'Successfully updated journal');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Journal $journal)
    {
        $warehouseStatusCheck = Warehouse::find($journal->warehouse_id);
        if ((int) $warehouseStatusCheck->is_open === 0 && auth()->user()->role !== 'Super Admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus journal. Gudang sedang di tutup.',
            ], 400);
        }

        $transactionsExist = $journal->transaction()->exists();
        // if ($transactionsExist) {
        //     return response()->json([
        //         'success' => false,
        //         'message' => 'Journal cannot be deleted because it has transactions'
        //     ]);
        // }
        $issued = Carbon::parse($journal->date_issued);

        if (! $issued->isToday() && auth()->user()->role !== 'Super Admin') {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus journal. Tanggal journal tidak boleh lebih kecil dari tanggal sekarang.',
            ], 400);
        }

        $log = new LogActivity;
        DB::beginTransaction();
        try {
            $journal->delete();
            if ($transactionsExist) {
                $journal->transaction()->delete();
            }

            $log->create([
                'user_id' => auth()->user()->id,
                'warehouse_id' => $journal->warehouse_id,
                'activity' => 'Deleted Journal',
                'description' => 'ID: '.$journal->id.' ('.$journal->description.' from '.$journal->cred->name.' to '.$journal->debt->name.' with amount: '.number_format($journal->amount, 0, ',', '.').' and fee amount: '.number_format($journal->fee_amount, 0, ',', '.').')',
            ]);

            if ($journal->date_issued) {
                try {
                    $dateIssued = Carbon::parse($journal->date_issued);

                    if ($dateIssued->lt(Carbon::now()->startOfDay())) {
                        $this->_updateBalancesDirectly($dateIssued);
                    }
                } catch (\Exception $e) {
                    Log::warning("Invalid date_issued format: {$journal->date_issued}");
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Journal deleted successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            // Flash an error message
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete journal',
            ]);
        }
    }

    public function createTransfer(Request $request)
    {
        // 1. Validasi Input (ditambahkan validasi date_issued & cegah akun sama)
        $request->validate([
            'debt_id' => 'required|exists:chart_of_accounts,id',
            'cred_id' => 'required|exists:chart_of_accounts,id|different:debt_id',
            'amount' => 'required|numeric|min:1',
            'trx_type' => 'required|string',
            'fee_amount' => 'required|numeric|min:0',
            'custName' => 'required|regex:/^[a-zA-Z0-9\s]+$/|min:3|max:30',
            'date_issued' => 'nullable|date',
        ], [
            'debt_id.required' => 'Akun debet harus diisi.',
            'cred_id.required' => 'Akun kredit harus diisi.',
            'cred_id.different' => 'Akun kredit tidak boleh sama dengan akun debet.',
            'custName.required' => 'Customer name harus diisi.',
            'custName.regex' => 'Customer name tidak valid.',
            'date_issued.date' => 'Format tanggal penerbitan tidak valid.',
        ]);

        $user = auth()->user();
        $warehouseStatusCheck = Warehouse::find($user->warehouse_id);
        $dateIssued = $request->date_issued ? Carbon::parse($request->date_issued) : now();

        // 2. Cek Status Cabang & Validasi Tanggal (Harus Hari Ini kecuali Super Admin)
        if ($errorResponse = $this->validateBranchAndDate($user, $dateIssued, $user->warehouse_id)) {
            return $errorResponse;
        }

        // 4. Cek Aturan Fee Bank
        if ($request->trx_type === 'Bank Fee' && (float) $request->fee_amount !== (float) $request->amount) {
            return response()->json([
                'success' => false,
                'message' => 'Fee Bank tidak boleh berbeda dengan jumlah transfer.',
            ], 422); // Diubah dari 500 ke 422
        }

        // 5. Format Deskripsi Transaction
        $custNameUpper = strtoupper($request->custName);
        $description = $request->description
            ? $request->description.' - '.$custNameUpper
            : $request->trx_type.' - '.$custNameUpper;

        DB::beginTransaction();
        try {
            $journal = Journal::create([
                'invoice' => Journal::invoice_journal(),
                'date_issued' => $dateIssued,
                'debt_id' => $request->debt_id,
                'cred_id' => $request->cred_id,
                'amount' => $request->amount,
                'fee_amount' => $request->fee_amount,
                'trx_type' => $request->trx_type,
                'description' => $description,
                'user_id' => $user->id,
                'warehouse_id' => $user->warehouse_id,
            ]);

            // Jika transaksi dilakukan secara backdate (oleh Super Admin), update saldo terkait secara langsung
            if ($dateIssued->lt(Carbon::now()->startOfDay())) {
                $this->_updateBalancesDirectly($dateIssued);
            }

            DB::commit();

            // Kirim notifikasi ke Super Admin jika fee admin tidak sesuai standar calculateFee dan selisihnya > Rp 5.000
            if ($journal->trx_type !== 'Bank Fee') {
                $numAmount = (float) $journal->amount;
                $actualFee = (float) $journal->fee_amount;
                $expectedFee = $numAmount < 10000
                    ? 0.0
                    : ($numAmount <= 100000 ? 3000.0 : ceil($numAmount / 2500000) * 5000.0);
                $feeDiff = abs($actualFee - $expectedFee);

                if ($actualFee !== $expectedFee && $feeDiff > 5000) {
                    try {
                        $superAdmins = User::where('role', 'Super Admin')->get();
                        $branchName = $warehouseStatusCheck?->name ?? 'Cabang';

                        if ($superAdmins->isNotEmpty()) {
                            $notifTitle = '⚠️ Fee Admin Tidak Sesuai Standar';
                            $notifBody = sprintf(
                                'User: %s (%s) | ID Jurnal: #%s | Nominal: Rp %s | Fee: Rp %s (Standar: Rp %s, Selisih: Rp %s) | Ket: %s',
                                $user->name,
                                $branchName,
                                $journal->id,
                                number_format($numAmount, 0, ',', '.'),
                                number_format($actualFee, 0, ',', '.'),
                                number_format($expectedFee, 0, ',', '.'),
                                number_format($feeDiff, 0, ',', '.'),
                                $journal->description
                            );

                            Notification::send($superAdmins, new SendPushNotification(
                                $notifTitle,
                                $notifBody,
                                [
                                    'type' => 'danger',
                                    'event' => 'fee_mismatch',
                                    'journal_id' => (string) $journal->id,
                                    'invoice' => (string) $journal->invoice,
                                    'user_name' => (string) $user->name,
                                    'amount' => (string) $numAmount,
                                    'fee_amount' => (string) $actualFee,
                                    'expected_fee' => (string) $expectedFee,
                                    'description' => (string) $journal->description,
                                ]
                            ));
                        }
                    } catch (\Throwable $notifError) {
                        Log::error('Failed to send Super Admin fee mismatch notification: '.$notifError->getMessage());
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Journal created successfully',
                'journal' => $journal->load('debt', 'cred'),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Failed to create transfer journal: {$e->getMessage()}", [
                'user_id' => $user->id,
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create journal: '.$e->getMessage(),
            ], 500);
        }
    }

    public function createVoucher(Request $request)
    {
        $request->validate([
            'date_issued' => 'nullable|date',
            'qty' => 'required|numeric|min:1',
            'price' => 'required|numeric|min:1',
            'product_id' => 'required',
        ], [
            'date_issued.date' => 'Format tanggal penerbitan tidak valid.',
            'qty.required' => 'Jumlah voucher harus diisi.',
            'qty.numeric' => 'Jumlah voucher harus berupa angka.',
            'qty.min' => 'Jumlah voucher harus lebih besar dari 0.',
            'price.required' => 'Harga voucher harus diisi.',
            'price.numeric' => 'Harga voucher harus berupa angka.',
            'price.min' => 'Harga voucher harus lebih besar dari 0.',
            'product_id.required' => 'Pilih produk terlebih dahulu.',
        ]);

        $user = auth()->user();
        $dateIssued = $request->date_issued ? Carbon::parse($request->date_issued) : now();

        if ($errorResponse = $this->validateBranchAndDate($user, $dateIssued, $user->warehouse_id)) {
            return $errorResponse;
        }

        $journal = new Journal;
        // $modal = $this->modal * $this->qty;
        $price = $request->price * $request->qty;
        $cost = Product::find($request->product_id)->cost;
        $modal = $cost * $request->qty;

        if ($cost > $price) {
            return response()->json([
                'success' => false,
                'message' => 'Harga jualan tidak boleh lebih besar dari harga modal.',
            ], 500);
        }

        $description = $request->description ?? 'Penjualan Voucher & SP';
        $fee = $price - $modal;
        $invoice = $journal->invoice_journal();

        DB::beginTransaction();
        try {
            $journal->create([
                'invoice' => $invoice,  // Menggunakan metode statis untuk invoice
                'date_issued' => $dateIssued,
                'debt_id' => 9,
                'cred_id' => 9,
                'amount' => $modal,
                'fee_amount' => $fee,
                'trx_type' => 'Voucher & SP',
                'description' => $description,
                'user_id' => $user->id,
                'warehouse_id' => $user->warehouse_id,
            ]);

            $sale = new Transaction([
                'date_issued' => $dateIssued,
                'invoice' => $invoice,
                'product_id' => $request->product_id,
                'quantity' => -$request->qty,
                'price' => $request->price,
                'cost' => $cost,
                'transaction_type' => 'Sales',
                'contact_id' => 1,
                'warehouse_id' => $user->warehouse_id,
                'user_id' => $user->id,
            ]);
            $sale->save();

            $product = Product::find($request->product_id);
            if ($product) {
                $productLog = (int) Transaction::where('product_id', $product->id)->sum('quantity');
                $product->update([
                    'sold' => (int) $product->sold + (int) $request->qty,
                    'end_stock' => (int) $product->init_stock + $productLog,
                ]);

                $whLog = (int) Transaction::where('product_id', $product->id)
                    ->where('warehouse_id', $user->warehouse_id)
                    ->sum('quantity');

                $warehouseStock = WarehouseStock::where('warehouse_id', $user->warehouse_id)
                    ->where('product_id', $product->id)
                    ->first();

                if ($warehouseStock) {
                    $warehouseStock->current_stock = (int) $warehouseStock->init_stock + $whLog;
                    $warehouseStock->save();
                } else {
                    WarehouseStock::create([
                        'warehouse_id' => $user->warehouse_id,
                        'product_id' => $product->id,
                        'init_stock' => 0,
                        'current_stock' => $whLog,
                    ]);
                }
            }

            if ($dateIssued->lt(now()->startOfDay())) {
                $this->_updateBalancesDirectly($dateIssued);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penjualan voucher berhasil, invoice: '.$invoice,
                'data' => $journal,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to create journal',
            ], 500);
        }
    }

    public function createDeposit(Request $request)
    {
        $journal = new Journal;
        $request->validate([
            'date_issued' => 'nullable|date',
            'cost' => 'required|numeric',
            'price' => 'required|numeric|gte:cost',
            // 'price' => 'required|numeric|min:' . $request->cost,
        ], [
            'date_issued.date' => 'Format tanggal penerbitan tidak valid.',
            'cost.required' => 'Biaya deposit harus diisi.',
            'cost.numeric' => 'Biaya deposit harus berupa angka.',
            'price.required' => 'Harga deposit harus diisi.',
            'price.numeric' => 'Harga deposit harus berupa angka.',
            'price.gte' => 'Harga jual harus lebih besar atau sama dengan harga modal.',
        ]);

        $user = auth()->user();
        $dateIssued = $request->date_issued ? Carbon::parse($request->date_issued) : now();

        if ($errorResponse = $this->validateBranchAndDate($user, $dateIssued, $user->warehouse_id)) {
            return $errorResponse;
        }

        if ($request->cost > $request->price) {
            return response()->json([
                'success' => false,
                'message' => 'Harga jualan tidak boleh lebih besar dari harga modal.',
            ], 500);
        }

        // $modal = $request->modal * $request->qty;
        $price = $request->price;
        $cost = $request->cost;

        $description = $request->description ?? 'Penjualan Pulsa Dll';
        $fee = $price - $cost;
        $invoice = Journal::invoice_journal();

        DB::beginTransaction();
        try {
            $journal->create([
                'invoice' => $invoice,  // Menggunakan metode statis untuk invoice
                'date_issued' => $dateIssued,
                'debt_id' => 9,
                'cred_id' => 9,
                'amount' => $cost,
                'fee_amount' => $fee,
                'trx_type' => 'Deposit',
                'description' => $description,
                'user_id' => $user->id,
                'warehouse_id' => $user->warehouse_id,
            ]);

            if ($dateIssued->lt(now()->startOfDay())) {
                $this->_updateBalancesDirectly($dateIssued);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Penjualan deposit berhasil, invoice: '.$invoice,
                'data' => $journal,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to create journal',
            ], 500);
        }
    }

    public function createMutation(Request $request)
    {
        $isExpense = $request->trx_type === 'Pengeluaran';
        $bankFeeAccount = ($isExpense || (float) $request->admin_fee > 0)
            ? ChartOfAccount::getBankAdminFeeAccount()
            : null;

        // Normalisasi transaksi jika merupakan pencatatan pengeluaran Biaya Administrasi Bank
        $isBankFeeExpense = $isExpense && (
            $request->active_tab === 'bankfee' ||
            $request->description === 'Biaya Administrasi Bank' ||
            (int) $request->debt_id === (int) ($bankFeeAccount?->id ?? ChartOfAccount::BANK_ADMIN_FEE)
        );

        if ($isBankFeeExpense && $bankFeeAccount) {
            $request->merge([
                'debt_id' => $bankFeeAccount->id,
                'description' => $request->description ?: 'Biaya Administrasi Bank',
            ]);
        }

        // 1. Validasi Input Terpusat
        $request->validate([
            'date_issued' => 'nullable|date',
            'debt_id' => 'required|exists:chart_of_accounts,id',
            'cred_id' => 'required|exists:chart_of_accounts,id|different:debt_id',
            'amount' => 'required|numeric|min:0',
            'trx_type' => 'required|string',
            'admin_fee' => 'nullable|numeric|min:0',
            'fee_amount' => 'nullable|numeric',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'description' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf($isExpense),
            ],
        ], [
            'admin_fee.numeric' => 'Biaya admin harus berupa angka.',
            'debt_id.required' => 'Akun debet harus diisi.',
            'cred_id.required' => 'Akun kredit harus diisi.',
            'cred_id.different' => 'Akun debet dan kredit tidak boleh sama.',
            'amount.required' => 'Jumlah harus diisi.',
            'amount.numeric' => 'Jumlah harus berupa angka.',
            'amount.min' => 'Jumlah minimal adalah 0.',
            'description.required' => 'Deskripsi wajib diisi untuk transaksi pengeluaran.',
        ]);

        // 2. Validasi Bisnis
        $rawNominal = abs((float) $request->amount ?: (float) $request->fee_amount);
        if ($rawNominal === 0.0) {
            return response()->json([
                'success' => false,
                'message' => $isExpense ? 'Jumlah pengeluaran tidak boleh 0.' : 'Jumlah mutasi kas tidak boleh 0.',
            ], 422);
        }

        $user = auth()->user();
        $dateIssued = $request->date_issued ? Carbon::parse($request->date_issued) : now();

        $adminFee = $isBankFeeExpense ? 0.0 : (float) ($request->admin_fee ?? 0);
        if ($adminFee > 0 && ! $bankFeeAccount) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Beban Biaya Administrasi Bank belum diatur di Chart of Accounts.',
            ], 422);
        }

        // 3. Persiapan Akun, Gudang & Nominal
        $debt = ($isBankFeeExpense && $bankFeeAccount)
            ? $bankFeeAccount
            : ChartOfAccount::find($request->debt_id);
        $cred = ChartOfAccount::find($request->cred_id);

        // Prioritaskan warehouse_id dari akun sumber (cred) yang mengeluarkan dana/biaya
        $warehouseId = $cred?->warehouse_id
            ?? $debt?->warehouse_id
            ?? $request->warehouse_id
            ?? $user->warehouse_id;

        if ($errorResponse = $this->validateBranchAndDate($user, $dateIssued, $warehouseId)) {
            return $errorResponse;
        }

        $description = $request->description ?: 'Mutasi Kas';
        $status = ($cred && $cred->account_id === 1 && $cred->warehouse_id === 1)
            ? ($request->confirmation ?? 0)
            : 1;

        $amount = $isBankFeeExpense ? $rawNominal : (float) $request->amount;
        $feeAmount = $isExpense ? -$rawNominal : (float) ($request->fee_amount ?? 0);

        DB::beginTransaction();
        try {
            // 4. Jurnal Utama
            $journal = Journal::create([
                'invoice' => Journal::invoice_journal(),
                'date_issued' => $dateIssued,
                'debt_id' => $debt->id,
                'cred_id' => $cred->id,
                'amount' => $amount,
                'is_confirmed' => $request->is_confirmed ?? 0,
                'status' => $status,
                'fee_amount' => $feeAmount,
                'trx_type' => $request->trx_type,
                'description' => $description,
                'user_id' => $user->id,
                'warehouse_id' => $warehouseId,
            ]);

            // 5. Cash Flow Pengeluaran Utama
            if ($isExpense) {
                $journal->cashFlow()->create([
                    'date_issued' => $dateIssued,
                    'amount' => $rawNominal,
                    'type' => 'expense',
                    'description' => $description,
                    'category' => $isBankFeeExpense ? 'Biaya Administrasi Bank' : ($debt?->name ?? 'Pengeluaran'),
                    'is_corporate' => 0,
                    'user_id' => $user->id,
                ]);
            }

            // 6. Jurnal & Cash Flow Biaya Admin (Jika ada pada Mutasi Kas)
            if ($adminFee > 0) {
                $adminJournal = Journal::create([
                    'invoice' => Journal::invoice_journal(),
                    'date_issued' => $dateIssued,
                    'debt_id' => $bankFeeAccount->id,
                    'cred_id' => $cred->id,
                    'amount' => $adminFee,
                    'fee_amount' => -$adminFee,
                    'trx_type' => 'Pengeluaran',
                    'description' => 'Biaya Administrasi Bank',
                    'user_id' => $user->id,
                    'warehouse_id' => $warehouseId,
                ]);

                $adminJournal->cashFlow()->create([
                    'date_issued' => $dateIssued,
                    'amount' => $adminFee,
                    'type' => 'expense',
                    'description' => 'Biaya Administrasi Bank - '.$description,
                    'category' => 'Biaya Administrasi Bank',
                    'is_corporate' => 0,
                    'user_id' => $user->id,
                ]);
            }

            // 7. Update Saldo Langsung untuk Backdate Transaction
            if ($dateIssued->lt(now()->startOfDay())) {
                $this->_updateBalancesDirectly($dateIssued);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Mutasi Kas berhasil dibuat.',
                'journal' => $journal->load(['debt.warehouse:id,name', 'cred']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Failed to create mutation journal: {$e->getMessage()}", [
                'user_id' => $user->id,
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal membuat mutasi kas: '.$e->getMessage(),
            ], 500);
        }
    }

    public function createMutationMultiple(Request $request)
    {
        $request->validate([
            'cred_id' => 'required|exists:chart_of_accounts,id',
            'amount' => 'required|numeric|min:0',
            'account_ids' => 'required|array',
            'account_ids.*' => 'exists:chart_of_accounts,id',
        ], [
            'admin_fee.numeric' => 'Biaya admin harus berupa angka.',
            'cred_id.required' => 'Akun kredit harus diisi.',
            'account_ids.required' => 'Akun debet harus diisi.',
            'account_ids.*.exists' => 'Akun debet tidak valid.',
        ]);

        $cred = ChartOfAccount::find($request->cred_id);
        $confirmation = $cred->account_id == 1 && $cred->warehouse_id == 1 ? $request->confirmation : 1;
        DB::beginTransaction();
        try {
            foreach ($request->account_ids as $account_id) {

                $journal = Journal::create([
                    'invoice' => Journal::invoice_journal(),  // Menggunakan metode statis untuk invoice
                    'date_issued' => $request->date_issued ?? now(),
                    'debt_id' => $account_id,
                    'cred_id' => $request->cred_id,
                    'amount' => $request->amount,
                    'is_confirmed' => 1,
                    'status' => $confirmation,
                    'fee_amount' => 0,
                    'trx_type' => 'Mutasi Kas',
                    'description' => $request->description ?? 'Penambahan Kas',
                    'user_id' => auth()->user()->id,
                    'warehouse_id' => 1,
                ]);
            }

            if ($request->date_issued) {
                try {
                    $dateIssued = Carbon::parse($request->date_issued);

                    if ($dateIssued->lt(Carbon::now()->startOfDay())) {
                        $this->_updateBalancesDirectly($dateIssued);
                    }
                } catch (\Exception $e) {
                    Log::warning("Invalid date_issued format: {$request->date_issued}");
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Mutasi Kas (Multiple) berhasil',
                'journal' => $journal->load(['debt', 'cred']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to create journal',
            ], 500);
        }
    }

    public function getJournalByWarehouse(string|int $warehouse, ?string $startDate, ?string $endDate, Request $request)
    {
        // 1. Handling Tanggal dengan Safe Carbon Parsing
        try {
            $parsedStartDate = $startDate ? Carbon::parse($startDate)->startOfDay() : now()->startOfDay();
            $parsedEndDate = $endDate ? Carbon::parse($endDate)->endOfDay() : now()->endOfDay();
        } catch (\Exception $e) {
            $parsedStartDate = now()->startOfDay();
            $parsedEndDate = now()->endOfDay();
        }

        // 2. Ambil ID Chart of Account (Jika 'all', ambil semua akun)
        $chartOfAccountsQuery = ChartOfAccount::query();
        if ($warehouse !== 'all') {
            $chartOfAccountsQuery->where('warehouse_id', $warehouse);
        }
        $chartOfAccounts = $chartOfAccountsQuery->pluck('id')->toArray();

        // 3. Query Utama
        $journals = Journal::with([
            'debt.warehouse:id,name,code',
            'cred.warehouse:id,name,code',
            'transaction.product',
            'user:id,name,email',
            'warehouse:id,name,code',
        ])
            ->where(function ($mainQuery) use ($chartOfAccounts, $warehouse, $parsedStartDate, $parsedEndDate) {

                // 🟢 KONDISI A: Berdasarkan Chart of Accounts + Filter Tanggal
                $mainQuery->where(function ($query) use ($chartOfAccounts, $parsedStartDate, $parsedEndDate) {
                    $query->where(function ($subQuery) use ($chartOfAccounts) {
                        $subQuery->whereIn('debt_id', $chartOfAccounts)
                            ->orWhereIn('cred_id', $chartOfAccounts);
                    })
                        ->whereBetween('date_issued', [$parsedStartDate, $parsedEndDate]);
                })

                    // 🟢 KONDISI B: Akun Khusus (ID 9) + Filter Gudang + Filter Tanggal
                    ->orWhere(function ($query) use ($warehouse, $parsedStartDate, $parsedEndDate) {
                        $query->where(function ($subQuery) {
                            $subQuery->where('debt_id', 9)
                                ->orWhere('cred_id', 9);
                        })
                            ->when($warehouse !== 'all', function ($q) use ($warehouse) {
                                $q->where('warehouse_id', $warehouse);
                            })
                            ->whereBetween('date_issued', [$parsedStartDate, $parsedEndDate]);
                    });
            })
            ->orderBy('date_issued', $request->sort ?? 'desc')
            ->get();

        // 4. Lampirkan user penerima (dari tabel attendances) untuk Mutasi Kas dari Pusat (warehouse_id = 1) ke Cabang
        $hqMutations = $journals->filter(function ($j) {
            return $j->trx_type === 'Mutasi Kas'
                && (int) ($j->cred?->warehouse_id ?? 0) === 1
                && (int) ($j->debt?->warehouse_id ?? 0) > 1;
        });

        if ($hqMutations->isNotEmpty()) {
            $targetWarehouseIds = $hqMutations
                ->map(fn ($j) => (int) $j->debt->warehouse_id)
                ->unique()
                ->values()
                ->all();

            $attendanceRows = DB::table('attendances')
                ->leftJoin('users', 'attendances.user_id', '=', 'users.id')
                ->leftJoin('contacts', 'attendances.contact_id', '=', 'contacts.id')
                ->whereIn('attendances.warehouse_id', $targetWarehouseIds)
                ->whereBetween('attendances.date', [
                    $parsedStartDate->toDateString(),
                    $parsedEndDate->toDateString(),
                ])
                ->where('attendances.approval_status', '!=', 'Rejected')
                ->select([
                    'attendances.id',
                    'attendances.warehouse_id',
                    'attendances.user_id',
                    'attendances.contact_id',
                    'attendances.date',
                    'attendances.time_in',
                    'users.name as user_name',
                    'users.role as user_role',
                    'contacts.name as contact_name',
                ])
                ->orderBy('attendances.time_in', 'asc')
                ->orderBy('attendances.id', 'asc')
                ->get()
                ->groupBy(fn ($row) => $row->warehouse_id.'_'.$row->date);

            foreach ($hqMutations as $j) {
                $issuedAt = Carbon::parse($j->date_issued);
                $lookupKey = ((int) $j->debt->warehouse_id).'_'.$issuedAt->toDateString();
                $candidates = $attendanceRows->get($lookupKey);

                if ($candidates && $candidates->isNotEmpty()) {
                    $txTime = $issuedAt->format('H:i:s');
                    $matched = null;

                    if ($txTime !== '00:00:00') {
                        $matched = $candidates
                            ->filter(fn ($att) => empty($att->time_in) || $att->time_in <= $txTime)
                            ->last();
                    }

                    $matched = $matched ?? $candidates->first();

                    $receiverName = ($matched->user_role === 'Super Admin' && ! empty($matched->contact_name))
                        ? $matched->contact_name
                        : ($matched->user_name ?? $matched->contact_name);

                    if ($receiverName) {
                        $j->setAttribute('receiver_user', [
                            'id' => (int) $matched->user_id,
                            'name' => $receiverName,
                            'time_in' => $matched->time_in,
                        ]);
                    }
                }
            }
        }

        return new AccountResource($journals, true, 'Successfully fetched journals');
    }

    public function getExpenses(string|int $warehouse, ?string $startDate = null, ?string $endDate = null)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $expenses = Journal::with('warehouse', 'cred:id,name')
            ->where(function ($query) use ($warehouse) {
                $query->when($warehouse !== 'all', function ($q) use ($warehouse) {
                    $q->where('warehouse_id', $warehouse);
                });
            })
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('trx_type', 'Pengeluaran')
            ->orderBy('id', 'desc')
            ->get();

        return new AccountResource($expenses, true, 'Successfully fetched chart of accounts');
    }

    public function getWarehouseBalance(?string $endDate = null)
    {
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();
        $previousDate = $endDate->copy()->subDay()->toDateString(); // Tanggal untuk mencari saldo awal

        // --- Perbaikan Kinerja: Pre-fetch data jurnal dan saldo sebelumnya dalam satu/dua kueri ---

        // 1. Ambil semua ChartOfAccount yang relevan
        $chartOfAccounts = ChartOfAccount::with(['account', 'limit'])->whereIn('account_id', [1, 2])->get();

        // Dapatkan semua ID akun untuk kueri berikutnya
        $allAccountIds = $chartOfAccounts->pluck('id')->toArray();

        // 2. Pre-fetch saldo akhir hari sebelumnya untuk SEMUA akun yang relevan
        // Menggunakan array asosiatif [chart_of_account_id => ending_balance] untuk look-up cepat
        $previousDayBalances = AccountBalance::whereIn('chart_of_account_id', $allAccountIds)
            ->where('balance_date', $previousDate)
            ->pluck('ending_balance', 'chart_of_account_id')
            ->toArray();

        // 3. Pre-fetch total debit aktivitas untuk HANYA tanggal $endDate
        $dailyDebits = Journal::selectRaw('debt_id as account_id, SUM(amount) as total_amount')
            ->whereIn('debt_id', $allAccountIds)
            ->whereBetween('date_issued', [$previousDate, $endDate])
            // HANYA AKTIVITAS HARI INI
            ->groupBy('debt_id')
            ->pluck('total_amount', 'account_id')
            ->toArray();

        // 4. Pre-fetch total credit aktivitas untuk HANYA tanggal $endDate
        $dailyCredits = Journal::selectRaw('cred_id as account_id, SUM(amount) as total_amount')
            ->whereIn('cred_id', $allAccountIds)
            ->whereBetween('date_issued', [$previousDate, $endDate])
            // HANYA AKTIVITAS HARI INI
            ->groupBy('cred_id')
            ->pluck('total_amount', 'account_id')
            ->toArray();

        // --- Logic untuk memeriksa dan memicu update saldo yang hilang ---
        $missingDatesToUpdate = [];
        foreach ($allAccountIds as $accountId) {
            // Memeriksa keberadaan saldo menggunakan chart_of_account_id
            if (! isset($previousDayBalances[$accountId])) {
                // Jika saldo hari sebelumnya tidak ditemukan di account_balances
                $missingDatesToUpdate[$previousDate] = true; // Tambahkan tanggal ini ke daftar
                Log::warning("Missing AccountBalance record for account ID {$accountId} on {$previousDate}. Will trigger update.");
            }
        }

        foreach (array_keys($missingDatesToUpdate) as $date) {
            Log::info("Calling _updateBalancesDirectly for missing date: {$date}");
            // Memanggil fungsi baru secara langsung di controller
            $this->_updateBalancesDirectly($date);
        }
        // --- Akhir logic pemicu ---

        // --- PENTING: Re-fetch previousDayBalances setelah _updateBalancesDirectly dipanggil ---
        // Ini memastikan bahwa jika _updateBalancesDirectly baru saja menambahkan data,
        // data tersebut akan tersedia untuk perhitungan saldo selanjutnya dalam permintaan ini.
        if (! empty($missingDatesToUpdate)) {
            Log::info('Re-fetching previous day balances after direct updates.');
            $previousDayBalances = AccountBalance::whereIn('chart_of_account_id', $allAccountIds)
                ->where('balance_date', $previousDate)
                ->pluck('ending_balance', 'chart_of_account_id')
                ->toArray();
            Log::info('Re-fetched '.count($previousDayBalances).' previous day balances.');
        }

        // --- Perhitungan Saldo per Akun ---
        foreach ($chartOfAccounts as $chartOfAccount) {
            // Mengambil saldo awal dari previousDayBalances atau fallback ke st_balance
            // Menggunakan chart_of_account_id untuk look-up di previousDayBalances
            $initBalance = $previousDayBalances[$chartOfAccount->id] ?? ($chartOfAccount->st_balance ?? 0.00);
            $normalBalance = $chartOfAccount->account->status ?? '';

            // Mengambil debit/credit hari ini dari pre-fetched arrays
            $debitToday = $dailyDebits[$chartOfAccount->id] ?? 0.00;
            $creditToday = $dailyCredits[$chartOfAccount->id] ?? 0.00;

            // Hitung saldo akhir
            $chartOfAccount->balance = $initBalance + ($normalBalance === 'D' ? $debitToday - $creditToday : $creditToday - $debitToday);
        }

        // --- Filter cash/bank accounts ---
        // Filter di sini harus menggunakan relasi 'account' karena acc_id ada di sana
        $sumtotalCash = $chartOfAccounts->filter(function ($coa) {
            return $coa->account && $coa->account->id === 1 && $coa->id !== 1; // Asumsi acc_id 1 untuk Cash
        });
        $sumtotalBank = $chartOfAccounts->filter(function ($coa) {
            return $coa->account && $coa->account->id === 2; // Asumsi acc_id 2 untuk Bank
        });

        // Ambil warehouse
        $warehouses = Warehouse::with('zone')->where('status', '!=', 0)->orderBy('name')->get();

        $totalProfitMonthly = Journal::selectRaw('
        SUM(CASE WHEN fee_amount > 0 THEN fee_amount ELSE 0 END) as total_fee,
        warehouse_id
                ')
            ->whereBetween('date_issued', [
                Carbon::parse($endDate)->startOfMonth(),
                Carbon::parse($endDate)->endOfMonth(),
            ])
            ->where('warehouse_id', '!=', 1)
            ->groupBy('warehouse_id')
            ->get()
            ->keyBy('warehouse_id'); // 👈 ini penting

        $data = [
            'warehouse' => $warehouses->map(function ($w) use ($chartOfAccounts, $totalProfitMonthly, $endDate) {
                return [
                    'id' => $w->id,
                    'name' => $w->name,
                    'zone_id' => $w->zone->id ?? null,
                    'status' => $w->status,
                    'is_open' => $w->is_open,
                    'updated_at' => $w->updated_at,
                    // Filter di sini juga harus menggunakan relasi 'account'
                    'cash' => $chartOfAccounts->filter(function ($coa) use ($w) {
                        return $coa->account && $coa->account->id === 1 && $coa->warehouse_id === $w->id;
                    })->sum('balance'),
                    'bank' => $chartOfAccounts->filter(function ($coa) use ($w) {
                        return $coa->account && $coa->account->id === 2 && $coa->warehouse_id === $w->id;
                    })->sum('balance'),
                    'average_profit' => $w->id === 1
                        ? 0
                        : (
                            isset($totalProfitMonthly[$w->id])
                            ? $totalProfitMonthly[$w->id]->total_fee / $this->countDaysInMonth($endDate)
                            : 0
                        ),
                    'total_limit' => AccountLimit::whereHas('chartOfAccount', function ($q) use ($w) {
                        $q->where('warehouse_id', $w->id);
                    })->sum('limit_amount'),
                    'total_cash_limit' => AccountLimit::whereHas('chartOfAccount', function ($q) use ($w) {
                        $q->where('warehouse_id', $w->id)->where('account_id', 1);
                    })->sum('limit_amount'),
                    'total_bank_limit' => AccountLimit::whereHas('chartOfAccount', function ($q) use ($w) {
                        $q->where('warehouse_id', $w->id)->where('account_id', 2);
                    })->sum('limit_amount'),
                ];
            }),
            'totalCash' => $sumtotalCash->sum('balance'),
            'totalBank' => $sumtotalBank->sum('balance'),
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * Validasi status cabang (harus buka) dan tanggal transaksi (harus hari ini) kecuali untuk Super Admin.
     */
    protected function validateBranchAndDate(?User $user, Carbon $dateIssued, ?int $warehouseId = null): ?JsonResponse
    {
        if ($user?->role === 'Super Admin') {
            return null;
        }

        $warehouseIds = array_values(array_unique(array_filter([
            $user?->warehouse_id,
            $warehouseId,
        ])));

        if (! empty($warehouseIds)) {
            $closedWarehouseExists = Warehouse::whereIn('id', $warehouseIds)
                ->where('is_open', 0)
                ->exists();

            if ($closedWarehouseExists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal membuat transaksi. Cabang sedang ditutup.',
                ], 400);
            }
        }

        if (! $dateIssued->isToday()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat membuat transaksi selain tanggal hari ini.',
            ], 422);
        }

        return null;
    }

    /**
     * Menghitung dan memperbarui saldo akun di tabel account_balances untuk tanggal tertentu.
     * Ini adalah replika logika dari Artisan Command UpdateAccountBalances,
     * dieksekusi secara langsung dalam controller.
     *
     * @param  string  $dateToUpdate  Tanggal untuk memperbarui saldo (YYYY-MM-DD).
     */
    protected function _updateBalancesDirectly(string $dateToUpdate): void
    {
        $targetDate = Carbon::parse($dateToUpdate)->toDateString();

        Log::info("Directly updating account balances for date: {$targetDate}...");

        try {
            Journal::_updateBalancesDirectly($targetDate);
            Log::info("Direct account balances update completed for {$targetDate}.");
        } catch (\Exception $e) {
            // Error sudah di-log di Journal::_updateBalancesDirectly
        }
    }

    public function getRevenueReport(?string $startDate, ?string $endDate)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $startDateLastMonth = Carbon::parse($startDate)->subMonth()->startOfMonth();
        $endDateLastMonth = Carbon::parse($startDate)->subMonth()->endOfMonth();

        return response()->json([
            'success' => true,
            'data' => [
                'revenue' => $this->fetchRevenueData($startDate, $endDate),
                'revenue_last_month' => $this->fetchRevenueData($startDateLastMonth, $endDateLastMonth),
            ],
        ], 200);
    }

    private function fetchRevenueData(?string $startDate, ?string $endDate)
    {
        return Journal::with(['warehouse'])
            ->selectRaw("
            warehouse_id,
            SUM(fee_amount) as sumfee,
            SUM(CASE WHEN debt_id = 2 AND warehouse_id != 1 THEN amount ELSE 0 END) as cash,
            SUM(CASE WHEN trx_type = 'Transfer Uang' THEN amount ELSE 0 END) as transfer,
            SUM(CASE WHEN trx_type = 'Tarik Tunai' THEN amount ELSE 0 END) as tarikTunai,
            SUM(CASE WHEN trx_type = 'Voucher & SP' THEN amount ELSE 0 END) as voucher,
            SUM(CASE WHEN trx_type = 'Accessories' THEN amount ELSE 0 END) as accessories,
            SUM(CASE WHEN trx_type = 'Deposit' THEN amount ELSE 0 END) as deposit,
            SUM(CASE WHEN trx_type = 'Bank Fee' THEN fee_amount ELSE 0 END) as bank_fee,
            SUM(CASE WHEN trx_type = 'Pengeluaran' THEN fee_amount ELSE 0 END) as raw_expense,
            COUNT(CASE WHEN trx_type NOT IN ('Pengeluaran', 'Mutasi Kas') THEN 1 END) as trx
        ")
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('trx_type', '!=', 'Jurnal Umum')
            ->groupBy('warehouse_id')
            ->orderBy('sumfee', 'desc')
            ->get()
            ->map(function ($r) {
                return [
                    'warehouse' => $r->warehouse->name ?? '',
                    'warehouseId' => $r->warehouse_id,
                    'warehouse_code' => $r->warehouse->code ?? '',
                    'zone_id' => $r->warehouse->warehouse_zone_id ?? null,
                    'cash' => (float) $r->cash,
                    'transfer' => (float) $r->transfer,
                    'tarikTunai' => (float) $r->tarikTunai,
                    'voucher' => (float) $r->voucher,
                    'accessories' => (float) $r->accessories,
                    'deposit' => (float) $r->deposit,
                    'bank_fee' => (float) $r->bank_fee,
                    'trx' => (int) $r->trx,
                    'expense' => -(float) $r->raw_expense,
                    'fee' => (float) ($r->sumfee ?? 0),
                ];
            });
    }

    public function getRevenueReportByWarehouse(int $warehouseId, int $month, int $year)
    {
        $startDate = Carbon::parse("$year-$month-01")->startOfMonth();
        $endDate = Carbon::parse("$year-$month-01")->endOfMonth();

        $journal = new Journal;
        $warehouse = Warehouse::findOrfail($warehouseId);

        // Data harian
        $revenue = $journal->selectRaw("
            DATE(date_issued) as date,
            SUM(CASE WHEN debt_id = 2 THEN amount ELSE 0 END) as cash,
            SUM(CASE WHEN trx_type = 'Transfer Uang' THEN amount ELSE 0 END) as transfer,
            SUM(CASE WHEN trx_type = 'Tarik Tunai' THEN amount ELSE 0 END) as tarikTunai,
            SUM(CASE WHEN trx_type = 'Voucher & SP' THEN amount ELSE 0 END) as voucher,
            SUM(CASE WHEN trx_type = 'Deposit' THEN amount ELSE 0 END) as deposit,
            COUNT(*) - COUNT(CASE WHEN trx_type = 'Pengeluaran' THEN 1 ELSE NULL END) as trx,
            -SUM(CASE WHEN trx_type = 'Pengeluaran' THEN fee_amount ELSE 0 END) as expense,
            SUM(fee_amount) as fee
        ")
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('warehouse_id', $warehouseId)
            ->whereNotIn('trx_type', ['Mutasi Kas', 'Jurnal Umum'])
            ->groupBy('date')
            ->get();

        // Total keseluruhan
        $totals = $journal->selectRaw("
            SUM(CASE WHEN debt_id = 2 THEN amount ELSE 0 END) as cash,
            SUM(CASE WHEN trx_type = 'Transfer Uang' THEN amount ELSE 0 END) as totalTransfer,
            SUM(CASE WHEN trx_type = 'Tarik Tunai' THEN amount ELSE 0 END) as totalTarikTunai,
            SUM(CASE WHEN trx_type = 'Voucher & SP' THEN amount ELSE 0 END) as totalVoucher,
            SUM(CASE WHEN trx_type = 'Deposit' THEN amount ELSE 0 END) as totalDeposit,
            COUNT(*) - COUNT(CASE WHEN trx_type = 'Pengeluaran' THEN 1 ELSE NULL END) as totalTrx,
            -SUM(CASE WHEN trx_type = 'Pengeluaran' THEN fee_amount ELSE 0 END) as totalExpense,
            SUM(fee_amount) as totalFee
        ")
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('warehouse_id', $warehouseId)
            ->whereNotIn('trx_type', ['Mutasi Kas', 'Jurnal Umum'])
            ->first();

        return response()->json([
            'success' => true,
            'data' => [
                'warehouse' => $warehouse,
                'revenue' => $revenue,
                'totals' => $totals,
            ],
        ], 200);
    }

    public function mutationHistory(int $account, string $startDate, string $endDate, Request $request)
    {
        $journal = new Journal;
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $journal = new Journal;
        $journals = $journal->with('debt.account', 'cred.account', 'warehouse', 'user')
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where(function ($query) use ($request) {
                $query->where('invoice', 'like', '%'.$request->search.'%')
                    ->orWhere('description', 'like', '%'.$request->search.'%')
                    ->orWhere('amount', 'like', '%'.$request->search.'%');
            })
            ->where(function ($query) use ($account) {
                $query->where('debt_id', $account)
                    ->orWhere('cred_id', $account);
            })
            ->orderBy('date_issued', 'asc')
            ->paginate(10, ['*'], 'mutationHistory');

        $total = $journal->with('debt.account', 'cred.account', 'warehouse', 'user')->where('debt_id', $account)
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->orWhere('cred_id', $account)
            ->WhereBetween('date_issued', [$startDate, $endDate])
            ->orderBy('date_issued', 'asc')
            ->get();

        $initBalanceDate = Carbon::parse($startDate)->subDay()->endOfDay();

        $debt_total = $total->where('debt_id', $account)->sum('amount');
        $cred_total = $total->where('cred_id', $account)->sum('amount');

        $data = [
            'journals' => $journals,
            'initBalance' => $journal->endBalanceBetweenDate($account, '0000-00-00', $initBalanceDate),
            'endBalance' => $journal->endBalanceBetweenDate($account, '0000-00-00', $endDate),
            'debt_total' => $debt_total,
            'cred_total' => $cred_total,
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    public function countDaysInMonth(?string $date = null)
    {
        $parsed = Carbon::parse($date);
        $selectedMonth = Carbon::create($parsed->year, $parsed->month, 1);
        $now = Carbon::now();

        return $selectedMonth->isSameMonth($now)
            ? $now->day
            : $selectedMonth->daysInMonth;
    }

    public function getRankByProfit()
    {
        $journal = new Journal;
        $startDate = Carbon::now()->startOfDay();
        $endDate = Carbon::now()->endOfDay();

        $revenue = $journal->with(['warehouse', 'user.contact:id,name,photo'])
            ->selectRaw('MAX(user_id) as user_id, warehouse_id, SUM(fee_amount) as total')
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('warehouse_id', '!=', 1)
            ->groupBy('warehouse_id')
            ->orderBy('total', 'desc')
            ->get();

        $totalProfitMonthly = Journal::selectRaw('SUM(CASE WHEN fee_amount > 0 THEN fee_amount ELSE 0 END) as total_fee_positive, warehouse_id')
            ->whereBetween('date_issued', [Carbon::parse($startDate)->startOfMonth(), Carbon::parse($endDate)->endOfMonth()])
            ->where('warehouse_id', '!=', 1)
            ->groupBy('warehouse_id')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'revenue' => $revenue,
                'totalProfitMonthly' => $totalProfitMonthly->map(function ($r) {
                    return [
                        'average_profit' => $r->total_fee_positive / $this->countDaysInMonth(Carbon::now()->startOfDay()),
                        'warehouse_id' => $r->warehouse_id,
                    ];
                }),
            ],
        ], 200);
    }

    public function updateConfirmStatus(int $id)
    {
        $journal = Journal::findOrFail($id);
        $journal->is_confirmed = ! $journal->is_confirmed;
        $journal->save();

        $message = $journal->is_confirmed ? 'Journal has been confirmed' : 'Journal has been unconfirmed';

        return response()->json([
            'success' => true,
            'data' => $journal,
            'message' => $message,
        ], 200);
    }

    public function updateConfirmStatusBatch(Request $request)
    {
        $ids = $request->journal_ids;

        foreach ($ids as $id) {
            $journal = Journal::findOrFail($id);
            $journal->is_confirmed = 1;
            $journal->save();
        }

        return response()->json([
            'success' => true,
            'data' => $journal,
            'message' => 'Journal has been updated',
        ], 200);
    }

    public function calcPercentegeTrxByWarehouse(?string $startDate = null, ?string $endDate = null)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $journal = DB::table('journals as j')
            ->leftJoin('chart_of_accounts as d', 'j.debt_id', '=', 'd.id')
            ->leftJoin('chart_of_accounts as c', 'j.cred_id', '=', 'c.id')
            ->join('warehouses as w', 'j.warehouse_id', '=', 'w.id')
            ->select(
                'j.warehouse_id',
                'w.name as warehouse_name',
                'w.code as warehouse_code',
                DB::raw('COUNT(DISTINCT j.id) as total'),
                DB::raw('SUM(CASE WHEN j.is_confirmed = 1 THEN 1 ELSE 0 END) as confirmed_count')
            )
            ->whereBetween('j.date_issued', [$startDate, $endDate])
            ->where('j.warehouse_id', '!=', 1)
            ->where(function ($query) {
                $query->where('d.account_id', 2)
                    ->orWhere('c.account_id', 2);
            })
            ->groupBy('j.warehouse_id', 'w.name', 'w.code')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $journal,
        ], 200);
    }

    public function mutationJournal(?string $startDate = null, ?string $endDate = null)
    {
        $startDate = $startDate ? Carbon::parse($startDate)->startOfDay() : Carbon::now()->startOfDay();
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();

        $journal = Journal::with(['debt.warehouse' => function ($query) {
            $query->select('id', 'name', 'latitude', 'longitude');
        }, 'cred'])
            ->whereBetween('date_issued', [$startDate, $endDate])
            ->where('trx_type', 'Mutasi Kas')
            ->whereHas('debt', function ($query) {
                $query->where('account_id', 1);
            })
            ->orderBy('date_issued', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $journal,
        ], 200);
    }

    public function getJournalByInvoiceNumber(string $invoice_number)
    {
        $journal = Journal::with(['debt.warehouse' => function ($query) {
            $query->select('id', 'name');
        }, 'cred'])->where('invoice', $invoice_number)->first();

        return response()->json([
            'success' => true,
            'data' => $journal,
        ], 200);
    }

    public function updateDeliveryStatus(int $id, int $status = 1)
    {
        $journal = Journal::findOrFail($id);
        $journal->status = $status;
        $journal->save();

        return response()->json([
            'success' => true,
            'data' => $journal,
            'message' => 'Delivery status has been updated',
        ], 200);
    }

    public function getProfitLossReport(string|int $warehouse, int $month, int $year)
    {
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = Carbon::create($year, $month, 1)->endOfMonth();

        $journal = Journal::selectRaw($warehouse === 'all' ? 'trx_type, SUM(CASE WHEN fee_amount > 0 THEN fee_amount ELSE 0 END) as total_fee_positive, SUM(CASE WHEN fee_amount < 0 THEN fee_amount ELSE 0 END) as total_fee_negative' : 'trx_type, warehouse_id, SUM(CASE WHEN fee_amount > 0 THEN fee_amount ELSE 0 END) as total_fee_positive, SUM(CASE WHEN fee_amount < 0 THEN fee_amount ELSE 0 END) as total_fee_negative')
            ->whereNotIn('trx_type', ['Mutasi Kas', 'Jurnal Umum'])
            ->whereBetween('date_issued', [$start, $end])
            ->when(
                $warehouse !== 'all',
                fn ($q) => $q->where('warehouse_id', $warehouse)
                    ->groupBy('trx_type', 'warehouse_id')
                    ->orderBy('total_fee_positive', 'desc')
            )
            ->when(
                $warehouse === 'all',
                fn ($q) => $q->groupBy('trx_type')
                    ->orderBy('total_fee_positive', 'desc')
            )
            ->get();

        $warehouse_data = Warehouse::with([
            'contact:id,name',
            'contact.employee:id,contact_id',
            'contact.employee.payroll' => fn ($q) => $q->where('payroll_date', Carbon::parse($end)->toDateString())->limit(1),
        ])
            ->select('id', 'name', 'contact_id')
            ->when(
                $warehouse !== 'all',
                fn ($q) => $q->where('id', $warehouse)
            )
            ->get();

        $payrollTotal = Payroll::selectRaw('SUM(total_gross_pay) as total_gross_pay, SUM(total_commissions) as total_commissions, SUM(total_allowances) as total_allowances, SUM(total_deductions) as total_deductions, SUM(net_pay) as net_pay')
            ->where('payroll_date', Carbon::parse($end)->toDateString())
            ->first();
        $expenses = Journal::with('debt:id,name')
            ->select('id', 'warehouse_id', 'debt_id', 'description', 'trx_type', 'fee_amount', 'date_issued')
            ->when(
                $warehouse !== 'all',
                fn ($q) => $q->where('warehouse_id', $warehouse)
            )
            ->whereBetween('date_issued', [$start, $end])
            ->where('trx_type', 'Pengeluaran')
            ->get();

        $data = [
            'warehouse_data' => $warehouse_data,
            'journal' => $journal,
            'payrollTotal' => $payrollTotal,
            'expenses' => $expenses,
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    public function createDelivery(Request $request)
    {
        // 1. Validasi Input Batch
        $validated = $request->validate([
            'deliveries' => 'required|array|min:1',
            'deliveries.*.type' => 'required|string|in:pick_up,delivery',
            'deliveries.*.amount' => 'required|numeric|gt:0',
            'deliveries.*.destination_id' => 'required|exists:warehouses,id',
            'deliveries.*.trx_type' => 'required|string',
            'deliveries.*.priority' => 'required|string|in:low,medium,high,urgent',
            'deliveries.*.description' => 'nullable|string|max:255',
            'deliveries.*.courier_id' => 'required_if:deliveries.*.type,delivery|nullable|exists:employees,id',
        ]);

        // Ambil Akun Kas Utama Asal (Pusat / ID 1)
        $sourceAccount = ChartOfAccount::where('warehouse_id', 1)
            ->where('is_primary_cash', true)
            ->first();

        if (! $sourceAccount) {
            return response()->json([
                'success' => false,
                'message' => 'Akun kas utama untuk gudang asal (Pusat) tidak ditemukan.',
            ], 422);
        }

        try {
            $createdJournals = [];

            // 2. Transaksi Database Batch
            DB::transaction(function () use ($validated, $sourceAccount, &$createdJournals) {
                foreach ($validated['deliveries'] as $item) {
                    // Ambil Akun Kas Utama Gudang Tujuan
                    $destinationAccount = ChartOfAccount::where('warehouse_id', $item['destination_id'])
                        ->where('is_primary_cash', true)
                        ->first();

                    if (! $destinationAccount) {
                        throw new \Exception("Akun kas utama untuk cabang tujuan (ID: {$item['destination_id']}) tidak ditemukan.");
                    }

                    // Ambil Receiver
                    $receiver = User::with('contact.employee')
                        ->where('warehouse_id', $item['destination_id'])
                        ->first();

                    // Create Journal
                    $journal = Journal::create([
                        'invoice' => Journal::invoice_journal(),
                        'date_issued' => now(),
                        'debt_id' => $destinationAccount->id,
                        'cred_id' => $sourceAccount->id,
                        'amount' => $item['amount'],
                        'is_confirmed' => 1,
                        'status' => 1,
                        'fee_amount' => 0,
                        'trx_type' => $item['trx_type'] ?? 'Mutasi Kas',
                        'description' => $item['description'] ?? 'Penambahan Kas',
                        'user_id' => auth()->id(),
                        'warehouse_id' => 1,
                    ]);

                    // Create Delivery Relation
                    $journal->delivery()->create([
                        'source_account_id' => $sourceAccount->id,
                        'destination_account_id' => $destinationAccount->id,
                        'courier_id' => $item['type'] === 'pick_up' ? null : ($item['courier_id'] ?? null),
                        'received_by_id' => $receiver?->contact?->employee?->id,
                        'status' => $item['type'] === 'pick_up' ? 'picked_up' : 'pending',
                        'priority' => $item['priority'] ?? 'low',
                    ]);

                    $createdJournals[] = [
                        'journal' => $journal,
                        'item' => $item,
                    ];
                }
            });

            // 3. Pengiriman Notifikasi FCM (Di luar Transaction)
            foreach ($createdJournals as $entry) {
                $journal = $entry['journal'];
                $item = $entry['item'];
                $courierName = 'Tanpa Kurir (Pick Up)'; // Default nama kurir

                // FCM ke Kurir (Jika tipe 'delivery' dan ada kurir)
                if (! empty($item['courier_id']) && $item['type'] !== 'pick_up') {
                    try {
                        $employee = Employee::with('contact.user')->find($item['courier_id']);
                        $courierName = $employee?->contact?->name ?? 'Kurir';
                        $courierUser = $employee?->contact?->user;

                        if ($courierUser?->fcm_token) {
                            $courierUser->notify(new SendPushNotification(
                                'Permintaan Kirim Uang',
                                'Kamu memiliki permintaan pengiriman uang: '.$journal->invoice,
                                [
                                    'journal_id' => (string) $journal->id,
                                    'type' => 'delivery_tasks',
                                ]
                            ));
                        }
                    } catch (\Exception $e) {
                        Log::error('FCM Courier Notification Error: '.$e->getMessage());
                    }
                }

                // FCM ke User Gudang Tujuan
                try {
                    $destWarehouse = Warehouse::with('users')->find($item['destination_id']);

                    if ($destWarehouse) {
                        foreach ($destWarehouse->users as $user) {
                            // Pastikan FCM Token dipasang pengecekannya
                            if ($user->fcm_token) {
                                $user->notify(new SendPushNotification(
                                    'Permintaan Kirim Uang',
                                    'Pengiriman uang sebesar Rp '.number_format($journal->amount, 0, ',', '.').' sedang diproses No. '.$journal->invoice.'. Kurir: '.$courierName,
                                    [
                                        'journal_id' => (string) $journal->id,
                                        'type' => 'delivery_tasks',
                                    ]
                                ));
                            }
                        }
                    }
                } catch (\Exception $e) {
                    Log::error('FCM Warehouse Users Notification Error: '.$e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => count($createdJournals).' Pengiriman berhasil dirilis!',
            ], 201);
        } catch (\Exception $e) {
            Log::error('Create Delivery System Error: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan sistem: '.$e->getMessage(),
            ], 500);
        }
    }

    public function createDeliveryMultiple(Request $request)
    {
        // 1. Validasi Input (Mendukung 'destination_ids' dari Form Multiple)
        $request->validate([
            'type' => 'required|string|in:pick_up,delivery',
            'amount' => 'required|numeric|gt:0',
            'destination_ids' => 'required|array|min:1',
            'trx_type' => 'required|string',
            'priority' => 'required|string|in:low,medium,high,urgent',
            'courier_id' => 'required_if:type,delivery|nullable|exists:employees,id',
        ]);

        $destinationIds = $request->input('destination_ids', []);

        // 2. Ambil Akun Kas Utama Asal (Gudang Pusat / Warehouse ID 1)
        $sourceAccount = ChartOfAccount::where('warehouse_id', 1)
            ->where('is_primary_cash', true)
            ->first();

        if (! $sourceAccount) {
            return response()->json([
                'success' => false,
                'message' => 'Akun kas utama untuk Gudang Pusat (ID: 1) tidak ditemukan.',
            ], 422);
        }

        // 3. Ambil Semua Akun Kas Utama Tujuan (Berdasarkan Array ID yang Dikirim)
        $destinationAccounts = ChartOfAccount::whereIn('warehouse_id', $destinationIds)
            ->orWhereIn('id', $destinationIds)
            ->where('is_primary_cash', true)
            ->get();

        if ($destinationAccounts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada akun kas utama yang valid untuk lokasi tujuan yang dipilih.',
            ], 422);
        }

        $createdJournals = [];
        $currentUserId = auth()->id();

        DB::beginTransaction();
        try {
            // 4. Loop dan Buat Jurnal & Delivery untuk Setiap Gudang Tujuan
            foreach ($destinationAccounts as $destAccount) {
                $journal = Journal::create([
                    'invoice' => Journal::invoice_journal(),
                    'date_issued' => now(),
                    'debt_id' => $destAccount->id,
                    'cred_id' => $sourceAccount->id,
                    'amount' => $request->amount,
                    'is_confirmed' => 1,
                    'status' => 1,
                    'fee_amount' => 0,
                    'trx_type' => $request->trx_type ?? 'Mutasi Kas',
                    'description' => $request->description ?? 'Penambahan Kas Multiple',
                    'user_id' => $currentUserId,
                    'warehouse_id' => $destAccount->warehouse_id,
                ]);

                $journal->delivery()->create([
                    'source_account_id' => $sourceAccount->id,
                    'destination_account_id' => $destAccount->id,
                    'courier_id' => $request->type === 'delivery' ? $request->courier_id : null,
                    'received_by_id' => $currentUserId,
                    'status' => $request->type === 'pick_up' ? 'picked_up' : 'pending',
                    'priority' => $request->priority ?? 'low',
                ]);

                $createdJournals[] = $journal;
            }

            // Simpan seluruh transaksi sekaligus
            DB::commit();

            // =========================================================================
            // 🔔 PENGIRIMAN NOTIFIKASI RANGKUMAN (1 Notifikasi untuk Semua Tugas)
            // =========================================================================
            if ($request->type === 'delivery' && $request->courier_id) {
                try {
                    $employee = Employee::find($request->courier_id);
                    $user = $employee?->contact?->user;

                    if ($user?->fcm_token) {
                        $totalCount = count($createdJournals);
                        $invoices = collect($createdJournals)->pluck('invoice')->implode(', ');

                        $user->notify(new SendPushNotification(
                            'Tugas Pengiriman Baru (Multiple)',
                            "Kamu mendapat {$totalCount} tugas pengiriman baru ({$invoices})",
                            [
                                'type' => 'delivery_tasks_multiple',
                                'total_tasks' => $totalCount,
                                'journal_ids' => collect($createdJournals)->pluck('id')->toArray(),
                            ]
                        ));

                        Log::info("Bulk FCM Notification sent to User ID {$user->id} for {$totalCount} deliveries.");
                    }
                } catch (\Exception $e) {
                    // Mencegah error FCM menghentikan respon sukses ke frontend
                    Log::error('Bulk FCM Notification Error: '.$e->getMessage());
                }
            }
            // =========================================================================

            return response()->json([
                'success' => true,
                'count' => count($createdJournals),
                'data' => $createdJournals,
                'message' => count($createdJournals).' Pengiriman berhasil dibuat.',
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create Multiple Delivery Error: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan sistem: '.$e->getMessage(),
            ], 500);
        }
    }

    public function yearlyProfitReport(?string $year = null)
    {
        $selectedYear = $year ? (int) $year : now()->year;

        // 1. Ambil data dari DB dalam bentuk Key-Value: [bulan => total]
        $profitByMonth = Journal::selectRaw('MONTH(date_issued) as month, SUM(fee_amount) as total')
            ->whereYear('date_issued', $selectedYear)
            ->groupByRaw('MONTH(date_issued)')
            ->pluck('total', 'month'); // Contoh output: [1 => 310000000, 2 => 345000000]

        // 2. Loop dari bulan 1 - 12. Jika bulan tidak ada di DB, isi dengan 0
        $monthlyRevenue = collect(range(1, 12))->map(function ($month) use ($profitByMonth) {
            return (float) ($profitByMonth->get($month) ?? 0);
        })->values();

        return response()->json([
            'success' => true,
            'year' => $selectedYear,
            'data' => $monthlyRevenue, // Output: [310000000, 345000000, ..., 0]
        ]);
    }

    public function warehouseCashMutation(Request $request)
    {
        $validated = $request->validate([
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id',
            'amount' => 'required|numeric|min:0',
            'description' => 'nullable|string|max:255',
            'date_issued' => 'nullable|date',
        ]);

        $srcPrimaryCash = ChartOfAccount::where('warehouse_id', $validated['from_warehouse_id'])->where('is_primary_cash', true)->first();
        $dstPrimaryCash = ChartOfAccount::where('warehouse_id', $validated['to_warehouse_id'])->where('is_primary_cash', true)->first();

        DB::beginTransaction();
        try {
            $journal = Journal::create([
                'invoice' => Journal::invoice_journal(),
                'date_issued' => $validated['date_issued'] ?? now(),
                'debt_id' => $dstPrimaryCash->id,
                'cred_id' => $srcPrimaryCash->id,
                'amount' => $validated['amount'],
                'is_confirmed' => 0,
                'status' => 1,
                'fee_amount' => 0,
                'trx_type' => 'Mutasi Kas',
                'description' => $validated['description'],
                'user_id' => auth()->id(),
                'warehouse_id' => $validated['from_warehouse_id'],
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Mutasi kas gudang berhasil dibuat.',
                'data' => $journal,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create Warehouse Cash Mutation Error: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan sistem: '.$e->getMessage(),
            ], 500);
        }
    }
}
