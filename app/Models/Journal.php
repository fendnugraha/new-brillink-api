<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Journal extends Model
{
    protected $guarded = [
        'id',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'fee_amount' => 'float',
        'debt_id' => 'integer',
        'cred_id' => 'integer',
    ];

    protected static function booted()
    {
        static::created(function ($journal) {
            if ($journal->warehouse_id) {
                $journal->warehouse->touch();
            }
        });
    }

    public function scopeFilterJournals($query, array $filters)
    {
        $query->when(! empty($filters['search']), function ($query) use ($filters) {
            $search = $filters['search'];
            $query->where(function ($query) use ($search) {
                $query->where('invoice', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('cred_id', 'like', '%'.$search.'%')
                    ->orWhere('debt_id', 'like', '%'.$search.'%')
                    ->orWhere('date_issued', 'like', '%'.$search.'%')
                    ->orWhere('trx_type', 'like', '%'.$search.'%')
                    ->orWhere('status', 'like', '%'.$search.'%')
                    ->orWhere('amount', 'like', '%'.$search.'%')
                    ->orWhere('fee_amount', 'like', '%'.$search.'%')
                    ->orWhereHas('debt', function ($query) use ($search) {
                        $query->where('acc_name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('cred', function ($query) use ($search) {
                        $query->where('acc_name', 'like', '%'.$search.'%');
                    });
            });
        });
    }

    public function scopeFilterAccounts($query, array $filters)
    {
        $query->when(! empty($filters['account']), function ($query) use ($filters) {
            $account = $filters['account'];
            $query->where('cred_id', $account)->orWhere('debt_id', $account);
        });
    }

    public function scopeFilterMutation($query, array $filters)
    {
        $query->when($filters['searchHistory'] ?? false, function ($query, $search) {
            $query->where(function ($query) use ($search) {
                $query->whereHas('debt', function ($q) use ($search) {
                    $q->where('acc_name', 'like', '%'.$search.'%');
                })
                    ->orWhereHas('cred', function ($q) use ($search) {
                        $q->where('acc_name', 'like', '%'.$search.'%');
                    });
            });
        });
    }

    public function debt()
    {
        return $this->belongsTo(ChartOfAccount::class, 'debt_id', 'id');
    }

    public function cred()
    {
        return $this->belongsTo(ChartOfAccount::class, 'cred_id', 'id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class, 'warehouse_id', 'warehouse_id');
    }

    public function transaction()
    {
        return $this->hasMany(Transaction::class, 'invoice', 'invoice');
    }

    public static function invoice_journal()
    {
        $rightExpr = DB::connection()->getDriverName() === 'sqlite' ? 'SUBSTR(invoice, -7)' : 'RIGHT(invoice, 7)';

        // Ambil nilai MAX(RIGHT(invoice, 7)) untuk user saat ini dan hari ini
        $lastInvoice = DB::table('journals')
            ->where('user_id', auth()->user()->id)
            ->where('trx_type', '!=', 'Sales')
            ->where('trx_type', '!=', 'Purchase')
            ->whereDate('created_at', today())
            ->max(DB::raw($rightExpr)); // Gunakan max langsung

        // Tentukan nomor urut invoice
        $kd = $lastInvoice ? (int) $lastInvoice + 1 : 1; // Jika ada, tambahkan 1, jika tidak mulai dari 1

        // Kembalikan format invoice
        return 'JR.BK.'.now()->format('dmY').'.'.auth()->user()->id.'.'.str_pad($kd, 7, '0', STR_PAD_LEFT);
    }

    public static function generate_invoice_journal($prefix, $table, $condition = [])
    {
        $rightExpr = DB::connection()->getDriverName() === 'sqlite' ? 'SUBSTR(invoice, -7)' : 'RIGHT(invoice, 7)';

        // Ambil nilai MAX(RIGHT(invoice, 7)) berdasarkan kondisi user dan tanggal
        $lastInvoice = DB::table($table)
            ->where('user_id', auth()->user()->id)
            ->whereDate('created_at', today())
            ->where($condition)
            ->max(DB::raw($rightExpr)); // Ambil nomor invoice terakhir (7 digit)

        // Tentukan nomor urut invoice
        $kd = $lastInvoice ? (int) $lastInvoice + 1 : 1; // Jika ada invoice, tambahkan 1, jika tidak mulai dari 1

        // Kembalikan format invoice
        return $prefix.'.'.now()->format('dmY').'.'.auth()->user()->id.'.'.str_pad($kd, 7, '0', STR_PAD_LEFT);
    }

    public function sales_journal()
    {
        return $this->generate_invoice_journal('SO.BK', 'transactions', [['transaction_type', '=', 'Sales']]);
    }

    public function purchase_journal()
    {
        // Untuk purchase journal, kita menambahkan kondisi agar hanya mengembalikan yang quantity > 0
        return $this->generate_invoice_journal('PO.BK', 'transactions', [['quantity', '>', 0], ['transaction_type', '=', 'Purchase']]);
    }

    public static function payable_invoice($contact_id)
    {
        return self::generate_invoice_journal('PY.BK.'.$contact_id, 'payables', [['contact_id', '=', $contact_id], ['payment_nth', '=', 0]]);
    }

    public static function receivable_invoice($contact_id)
    {
        return self::generate_invoice_journal('RC.BK.'.$contact_id, 'receivables', [['contact_id', '=', $contact_id], ['payment_nth', '=', 0]]);
    }

    public static function endBalanceBetweenDate(int $account_code, string $start_date, string $end_date)
    {
        $initBalance = ChartOfAccount::with('account')->where('id', $account_code)->first();

        $transactions = self::where(function ($query) use ($account_code) {
            $query
                ->where('debt_id', $account_code)
                ->orWhere('cred_id', $account_code);
        })
            ->whereBetween('date_issued', [
                $start_date,
                $end_date,
            ])
            ->get();

        $debit = $transactions->where('debt_id', $account_code)->sum('amount');
        $credit = $transactions->where('cred_id', $account_code)->sum('amount');

        if ($initBalance->account->status == 'D') {
            return $initBalance->st_balance + $debit - $credit;
        } else {
            return $initBalance->st_balance + $credit - $debit;
        }
    }

    public static function equityCount($end_date, $includeEquity = true)
    {
        $coa = ChartOfAccount::all();

        foreach ($coa as $coaItem) {
            $coaItem->balance = self::endBalanceBetweenDate($coaItem->acc_code, '0000-00-00', $end_date);
        }

        $initBalance = $coa->where('acc_code', '30100-001')->first()->st_balance;
        $assets = $coa->whereIn('account_id', \range(1, 18))->sum('balance');
        $liabilities = $coa->whereIn('account_id', \range(19, 25))->sum('balance');
        $equity = $coa->where('account_id', 26)->sum('balance');

        // Use Eloquent to update a specific record
        ChartOfAccount::where('acc_code', '30100-001')->update(['st_balance' => $initBalance + $assets - $liabilities - $equity]);

        // Return the calculated equity
        return ($includeEquity ? $initBalance : 0) + $assets - $liabilities - ($includeEquity ? $equity : 0);
    }

    public function profitLossCount($start_date, $end_date)
    {
        // Use relationships if available
        $start_date = Carbon::parse($start_date)->copy()->startOfDay();
        $end_date = Carbon::parse($end_date)->copy()->endOfDay();

        $coa = ChartOfAccount::with('account')->whereIn('account_id', \range(27, 45))->get();

        $transactions = $this->selectRaw('debt_id, cred_id, SUM(amount) as total')
            ->whereBetween('date_issued', [$start_date, $end_date])
            ->groupBy('debt_id', 'cred_id')
            ->get();

        foreach ($coa as $value) {
            $debit = $transactions->where('debt_id', $value->acc_code)->sum('total');
            $credit = $transactions->where('cred_id', $value->acc_code)->sum('total');

            $value->balance = ($value->account->status == 'D') ? ($value->st_balance + $debit - $credit) : ($value->st_balance + $credit - $debit);
        }

        // Use collections for filtering
        $revenue = $coa->whereIn('account_id', \range(27, 30))->sum('balance');
        $cost = $coa->whereIn('account_id', \range(31, 32))->sum('balance');
        $expense = $coa->whereIn('account_id', \range(33, 45))->sum('balance');

        // Use Eloquent to update a specific record if it exists
        $specificRecord = ChartOfAccount::where('acc_code', '30100-002')->first();
        if ($specificRecord) {
            $specificRecord->update(['st_balance' => $revenue - $cost - $expense]);
        }

        // Return the calculated profit or loss
        return $revenue - $cost - $expense;
    }

    public function cashflowCount($start_date, $end_date)
    {
        $cashAccount = ChartOfAccount::all();

        $transactions = $this->selectRaw('debt_id, cred_id, SUM(amount) as total')
            ->whereBetween('date_issued', [$start_date, $end_date])
            ->groupBy('debt_id', 'cred_id')
            ->get();

        foreach ($cashAccount as $value) {
            $debit = $transactions->where('debt_id', $value->acc_code)->sum('total');

            $credit = $transactions->where('cred_id', $value->acc_code)->sum('total');

            $value->balance = $debit - $credit;
        }

        $result = $cashAccount->whereIn('account_id', [1, 2])->sum('balance');

        return $result;
    }

    public static function _updateBalancesDirectly(string $dateToUpdate): void
    {
        $targetDate = Carbon::parse($dateToUpdate)->toDateString();

        try {
            $chartOfAccounts = ChartOfAccount::with('account:id,status')->get();

            if ($chartOfAccounts->isEmpty()) {
                return;
            }

            $debits = Journal::selectRaw('debt_id, SUM(amount) as total_amount')
                ->where('date_issued', '<=', $targetDate)
                ->groupBy('debt_id')
                ->pluck('total_amount', 'debt_id');

            $credits = Journal::selectRaw('cred_id, SUM(amount) as total_amount')
                ->where('date_issued', '<=', $targetDate)
                ->groupBy('cred_id')
                ->pluck('total_amount', 'cred_id');

            $now = now();
            $rows = [];

            foreach ($chartOfAccounts as $chartOfAccount) {
                $initBalance = (float) ($chartOfAccount->st_balance ?? 0.00);
                $totalDebit = (float) ($debits[$chartOfAccount->id] ?? 0.00);
                $totalCredit = (float) ($credits[$chartOfAccount->id] ?? 0.00);
                $normalBalance = $chartOfAccount->account->status ?? '';

                $endingBalance = $normalBalance === 'D'
                    ? $initBalance + $totalDebit - $totalCredit
                    : $initBalance + $totalCredit - $totalDebit;

                $rows[] = [
                    'chart_of_account_id' => $chartOfAccount->id,
                    'balance_date' => $targetDate,
                    'ending_balance' => $endingBalance,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            AccountBalance::upsert(
                $rows,
                ['chart_of_account_id', 'balance_date'],
                ['ending_balance', 'updated_at']
            );
        } catch (\Exception $e) {
            Log::error("Error during direct balance update for date {$targetDate}: {$e->getMessage()}", [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    public static function balancesByWarehouse($warehouseId, string $endDate)
    {
        $endDate = $endDate ? Carbon::parse($endDate)->endOfDay() : Carbon::now()->endOfDay();
        $previousDate = $endDate->copy()->subDay()->toDateString();

        $chartOfAccounts = ChartOfAccount::with(['account:status,id', 'limit', 'warehouse:id,code,name,status,is_open'])
            ->when($warehouseId !== 'all', function ($query) use ($warehouseId) {
                $query->where('warehouse_id', $warehouseId);
            }, function ($query) {
                $query->whereNotNull('warehouse_id')
                    ->whereHas('warehouse', function ($q) {
                        $q->where('status', '!=', 0);
                    });
            })
            ->whereIn('account_id', [1, 2])
            ->get();

        $allAccountIds = $chartOfAccounts->pluck('id')->toArray();

        $previousDayBalances = AccountBalance::whereIn('chart_of_account_id', $allAccountIds)
            ->where('balance_date', $previousDate)
            ->pluck('ending_balance', 'chart_of_account_id')
            ->toArray();

        $debit = Journal::selectRaw('debt_id as account_id, SUM(amount) as total_amount')
            ->whereIn('debt_id', $allAccountIds)
            ->whereBetween('date_issued', [$previousDate, $endDate])
            ->groupBy('debt_id')
            ->pluck('total_amount', 'account_id')
            ->toArray();

        $credit = Journal::selectRaw('cred_id as account_id, SUM(amount) as total_amount')
            ->whereIn('cred_id', $allAccountIds)
            ->whereBetween('date_issued', [$previousDate, $endDate])
            ->groupBy('cred_id')
            ->pluck('total_amount', 'account_id')
            ->toArray();

        $missingDatesToUpdate = [];
        foreach ($allAccountIds as $accountId) {
            if (! isset($previousDayBalances[$accountId])) {
                $missingDatesToUpdate[$previousDate] = true;
            }
        }

        foreach (array_keys($missingDatesToUpdate) as $date) {
            Log::info("Missing balance update for date: {$date}");
            Journal::_updateBalancesDirectly($date);
        }

        if (! empty($missingDatesToUpdate)) {
            $previousDayBalances = AccountBalance::whereIn('chart_of_account_id', $allAccountIds)
                ->where('balance_date', $previousDate)
                ->pluck('ending_balance', 'chart_of_account_id')
                ->toArray();
        }

        foreach ($chartOfAccounts as $chartOfAccount) {
            // Mengambil saldo awal dari previousDayBalances atau fallback ke st_balance
            // Menggunakan chart_of_account_id untuk look-up di previousDayBalances
            $initBalance = $previousDayBalances[$chartOfAccount->id] ?? ($chartOfAccount->st_balance ?? 0.00);
            $normalBalance = $chartOfAccount->account->status ?? '';

            // Mengambil debit/credit hari ini dari pre-fetched arrays
            $debitToday = $debit[$chartOfAccount->id] ?? 0.00;
            $creditToday = $credit[$chartOfAccount->id] ?? 0.00;

            // Hitung saldo akhir
            $chartOfAccount->balance = $initBalance + ($normalBalance === 'D' ? $debitToday - $creditToday : $creditToday - $debitToday);
        }

        $sumtotalCash = $chartOfAccounts->filter(function ($coa) {
            return $coa->account && $coa->account->id === 1; // Asumsi acc_id 1 untuk Cash
        });
        $sumtotalBank = $chartOfAccounts->filter(function ($coa) {
            return $coa->account && $coa->account->id === 2; // Asumsi acc_id 2 untuk Bank
        });

        return [
            'chartOfAccounts' => $chartOfAccounts,
            'sumtotalBank' => $sumtotalBank->sum('balance'),
            'sumtotalCash' => $sumtotalCash->sum('balance'),
        ];
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class, 'journal_id');
    }

    public function cashFlow(): HasOne
    {
        return $this->hasOne(CashFlow::class, 'journal_id');
    }
}
