<?php

use App\Models\Account;
use App\Models\CashFlow;
use App\Models\ChartOfAccount;
use App\Models\Contact;
use App\Models\Journal;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->warehouse = Warehouse::create([
        'code' => 'HQ1',
        'name' => 'Headquarters',
        'is_open' => true,
    ]);

    $this->cashAccountType = Account::create([
        'code' => '101',
        'name' => 'Kas',
        'status' => 'D',
        'type' => 'Asset',
    ]);

    $this->bankAccountType = Account::create([
        'code' => '102',
        'name' => 'Bank',
        'status' => 'D',
        'type' => 'Asset',
    ]);

    $this->expenseAccountType = Account::create([
        'code' => '601',
        'name' => 'Beban Operasional',
        'status' => 'D',
        'type' => 'Expense',
    ]);

    $this->primaryCash = ChartOfAccount::create([
        'code' => '10100-001',
        'name' => 'Kas Utama HQ',
        'account_id' => $this->cashAccountType->id,
        'warehouse_id' => $this->warehouse->id,
        'is_primary_cash' => true,
        'st_balance' => 1000000,
    ]);

    $this->bankSource = ChartOfAccount::create([
        'code' => '10200-001',
        'name' => 'Bank BCA HQ',
        'account_id' => $this->bankAccountType->id,
        'warehouse_id' => $this->warehouse->id,
        'is_primary_cash' => false,
        'st_balance' => 5000000,
    ]);

    $this->bankDest = ChartOfAccount::create([
        'code' => '10200-002',
        'name' => 'Bank BRI HQ',
        'account_id' => $this->bankAccountType->id,
        'warehouse_id' => $this->warehouse->id,
        'is_primary_cash' => false,
        'st_balance' => 2000000,
    ]);

    $this->bankFeeCoa = ChartOfAccount::create([
        'code' => '60113-003',
        'name' => 'Beban Biaya Administrasi Bank',
        'account_id' => $this->expenseAccountType->id,
        'warehouse_id' => null,
        'is_primary_cash' => false,
        'st_balance' => 0,
    ]);

    $this->user = User::factory()->create([
        'warehouse_id' => $this->warehouse->id,
        'role' => 'Super Admin',
    ]);
});

test('mutasi kas with admin fee records admin fee to Beban Biaya Administrasi Bank instead of Kas Utama', function () {
    $this->actingAs($this->user);

    $response = $this->postJson('/api/create-mutation', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 100000,
        'trx_type' => 'Mutasi Kas',
        'admin_fee' => 2500,
        'warehouse_id' => $this->warehouse->id,
        'description' => 'Transfer antar bank',
    ]);

    $response->assertStatus(201);

    // Verify Main Journal (Mutasi Kas)
    $this->assertDatabaseHas('journals', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 100000,
        'trx_type' => 'Mutasi Kas',
    ]);

    // Verify Admin Fee Journal
    // CRITICAL: debt_id must be Beban Biaya Administrasi Bank, NOT Kas Utama
    $this->assertDatabaseHas('journals', [
        'debt_id' => $this->bankFeeCoa->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 2500,
        'fee_amount' => -2500,
        'trx_type' => 'Pengeluaran',
        'description' => 'Biaya Administrasi Bank',
    ]);

    // Ensure Kas Utama is NOT debited
    $this->assertDatabaseMissing('journals', [
        'debt_id' => $this->primaryCash->id,
        'description' => 'Biaya Administrasi Bank',
    ]);

    // Verify Cash Flow for Admin Fee is positive and categorized properly
    $adminJournal = Journal::where('description', 'Biaya Administrasi Bank')->first();
    expect($adminJournal)->not->toBeNull();
    expect($adminJournal->debt_id)->toBe($this->bankFeeCoa->id);

    $this->assertDatabaseHas('cash_flows', [
        'journal_id' => $adminJournal->id,
        'amount' => 2500,
        'type' => 'expense',
        'category' => 'Biaya Administrasi Bank',
    ]);
});

test('pengeluaran with active_tab bankfee normalizes debt_id to Beban Biaya Administrasi Bank', function () {
    $this->actingAs($this->user);

    // Frontend sends primaryCash id as dummy debt_id when active_tab is bankfee
    $response = $this->postJson('/api/create-mutation', [
        'debt_id' => $this->primaryCash->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 2500,
        'fee_amount' => -2500,
        'trx_type' => 'Pengeluaran',
        'description' => 'Biaya Administrasi Bank',
        'active_tab' => 'bankfee',
        'warehouse_id' => $this->warehouse->id,
    ]);

    $response->assertStatus(201);

    // Verify Journal debt_id is normalized to Beban Biaya Administrasi Bank
    $this->assertDatabaseHas('journals', [
        'debt_id' => $this->bankFeeCoa->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 2500,
        'fee_amount' => -2500,
        'trx_type' => 'Pengeluaran',
    ]);

    // Ensure Kas Utama is NOT debited
    $this->assertDatabaseMissing('journals', [
        'debt_id' => $this->primaryCash->id,
        'trx_type' => 'Pengeluaran',
    ]);

    // Verify Cash Flow has correct category and positive amount
    $this->assertDatabaseHas('cash_flows', [
        'amount' => 2500,
        'type' => 'expense',
        'category' => 'Biaya Administrasi Bank',
    ]);
});

test('mutasi kas without admin fee does not create secondary journal or cashflow', function () {
    $this->actingAs($this->user);

    $response = $this->postJson('/api/create-mutation', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 50000,
        'trx_type' => 'Mutasi Kas',
        'admin_fee' => 0,
        'warehouse_id' => $this->warehouse->id,
        'description' => 'Mutasi Kas Tanpa Biaya',
    ]);

    $response->assertStatus(201);
    expect(Journal::count())->toBe(1);
    expect(CashFlow::count())->toBe(0);
});

test('mutasi kas rejects 0 amount', function () {
    $this->actingAs($this->user);

    $response = $this->postJson('/api/create-mutation', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 0,
        'trx_type' => 'Mutasi Kas',
        'warehouse_id' => $this->warehouse->id,
    ]);

    $response->assertStatus(422)
        ->assertJson([
            'success' => false,
            'message' => 'Jumlah mutasi kas tidak boleh 0.',
        ]);
});

test('backdated mutasi kas with admin fee updates account balances', function () {
    $this->actingAs($this->user);

    $backdate = Carbon::yesterday()->format('Y-m-d H:i:s');

    $response = $this->postJson('/api/create-mutation', [
        'date_issued' => $backdate,
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 100000,
        'trx_type' => 'Mutasi Kas',
        'admin_fee' => 2500,
        'warehouse_id' => $this->warehouse->id,
        'description' => 'Backdate mutation',
    ]);

    $response->assertStatus(201);

    // Verify account balances record was created for yesterday
    $this->assertDatabaseHas('account_balances', [
        'chart_of_account_id' => $this->bankSource->id,
        'balance_date' => Carbon::yesterday()->toDateString(),
    ]);
});

test('createMutation resolves warehouse_id from cred account when request warehouse_id mismatches or is omitted', function () {
    $this->actingAs($this->user); // user belongs to $this->warehouse (HQ1)

    $branchWarehouse = Warehouse::create([
        'code' => 'BR2',
        'name' => 'Branch 2',
        'is_open' => true,
    ]);

    $branchBank = ChartOfAccount::create([
        'code' => '10200-099',
        'name' => 'Bank BCA Branch 2',
        'account_id' => $this->bankAccountType->id,
        'warehouse_id' => $branchWarehouse->id,
        'is_primary_cash' => false,
        'st_balance' => 3000000,
    ]);

    // Super Admin sends warehouse_id of HQ (1) while swapping/mutating from Branch 2 account to HQ account
    $response = $this->postJson('/api/create-mutation', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $branchBank->id,
        'amount' => 250000,
        'trx_type' => 'Mutasi Kas',
        'admin_fee' => 2500,
        'warehouse_id' => $this->warehouse->id,
        'description' => 'Setoran transfer cabang ke pusat',
    ]);

    $response->assertStatus(201);

    // Both main journal and admin fee journal must be recorded under Branch 2 ($branchBank->warehouse_id)
    $this->assertDatabaseHas('journals', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $branchBank->id,
        'amount' => 250000,
        'trx_type' => 'Mutasi Kas',
        'warehouse_id' => $branchWarehouse->id,
    ]);

    $this->assertDatabaseHas('journals', [
        'debt_id' => $this->bankFeeCoa->id,
        'cred_id' => $branchBank->id,
        'amount' => 2500,
        'fee_amount' => -2500,
        'trx_type' => 'Pengeluaran',
        'description' => 'Biaya Administrasi Bank',
        'warehouse_id' => $branchWarehouse->id,
    ]);
});

test('non-Super Admin cannot create transfer, voucher, deposit, or mutation when branch is closed', function () {
    $closedWarehouse = Warehouse::create([
        'code' => 'BR-CLOSED',
        'name' => 'Closed Branch',
        'is_open' => 0,
    ]);

    $staff = User::factory()->create([
        'warehouse_id' => $closedWarehouse->id,
        'role' => 'Staff',
    ]);

    $product = Product::create([
        'code' => 'VCH001',
        'name' => 'Voucher 10GB',
        'cost' => 10000,
        'price' => 12000,
    ]);

    $this->actingAs($staff);

    // 1. createTransfer
    $this->postJson('/api/create-transfer', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 50000,
        'trx_type' => 'Transfer Uang',
        'fee_amount' => 3000,
        'custName' => 'Budi Santoso',
    ])->assertStatus(400)
        ->assertJson([
            'success' => false,
            'message' => 'Gagal membuat transaksi. Cabang sedang ditutup.',
        ]);

    // 2. createVoucher
    $this->postJson('/api/create-voucher', [
        'product_id' => $product->id,
        'qty' => 1,
        'price' => 12000,
    ])->assertStatus(400)
        ->assertJson([
            'success' => false,
            'message' => 'Gagal membuat transaksi. Cabang sedang ditutup.',
        ]);

    // 3. createDeposit
    $this->postJson('/api/create-deposit', [
        'cost' => 10000,
        'price' => 12000,
    ])->assertStatus(400)
        ->assertJson([
            'success' => false,
            'message' => 'Gagal membuat transaksi. Cabang sedang ditutup.',
        ]);

    // 4. createMutation
    $this->postJson('/api/create-mutation', [
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 50000,
        'trx_type' => 'Mutasi Kas',
    ])->assertStatus(400)
        ->assertJson([
            'success' => false,
            'message' => 'Gagal membuat transaksi. Cabang sedang ditutup.',
        ]);
});

test('non-Super Admin cannot create transfer, voucher, deposit, or mutation on dates other than today', function () {
    $staff = User::factory()->create([
        'warehouse_id' => $this->warehouse->id,
        'role' => 'Staff',
    ]);

    $product = Product::create([
        'code' => 'VCH002',
        'name' => 'Voucher 20GB',
        'cost' => 20000,
        'price' => 25000,
    ]);

    $this->actingAs($staff);

    foreach ([Carbon::yesterday()->toDateTimeString(), Carbon::tomorrow()->toDateTimeString()] as $nonTodayDate) {
        // 1. createTransfer
        $this->postJson('/api/create-transfer', [
            'date_issued' => $nonTodayDate,
            'debt_id' => $this->bankDest->id,
            'cred_id' => $this->bankSource->id,
            'amount' => 50000,
            'trx_type' => 'Transfer Uang',
            'fee_amount' => 3000,
            'custName' => 'Budi Santoso',
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Tidak dapat membuat transaksi selain tanggal hari ini.',
            ]);

        // 2. createVoucher
        $this->postJson('/api/create-voucher', [
            'date_issued' => $nonTodayDate,
            'product_id' => $product->id,
            'qty' => 1,
            'price' => 25000,
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Tidak dapat membuat transaksi selain tanggal hari ini.',
            ]);

        // 3. createDeposit
        $this->postJson('/api/create-deposit', [
            'date_issued' => $nonTodayDate,
            'cost' => 10000,
            'price' => 12000,
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Tidak dapat membuat transaksi selain tanggal hari ini.',
            ]);

        // 4. createMutation
        $this->postJson('/api/create-mutation', [
            'date_issued' => $nonTodayDate,
            'debt_id' => $this->bankDest->id,
            'cred_id' => $this->bankSource->id,
            'amount' => 50000,
            'trx_type' => 'Mutasi Kas',
        ])->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Tidak dapat membuat transaksi selain tanggal hari ini.',
            ]);
    }
});

test('Super Admin can create transfer, voucher, deposit, and mutation when branch is closed and on non-today dates', function () {
    $this->warehouse->update(['is_open' => 0]);

    // Ensure ChartOfAccount id 9 and Contact id 1 exist for voucher & deposit
    DB::table('chart_of_accounts')->insert([
        'id' => 9,
        'code' => '10100-009',
        'name' => 'Kas Voucher & Deposit',
        'account_id' => $this->cashAccountType->id,
        'warehouse_id' => $this->warehouse->id,
        'is_primary_cash' => false,
        'st_balance' => 0,
    ]);

    DB::table('contacts')->insert([
        'id' => 1,
        'name' => 'General Customer',
    ]);

    $product = Product::create([
        'code' => 'VCH003',
        'name' => 'Voucher 50GB',
        'cost' => 30000,
        'price' => 35000,
    ]);

    $this->actingAs($this->user); // Super Admin
    $yesterday = Carbon::yesterday()->toDateTimeString();

    $this->postJson('/api/create-transfer', [
        'date_issued' => $yesterday,
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 50000,
        'trx_type' => 'Transfer Uang',
        'fee_amount' => 3000,
        'custName' => 'Budi Santoso',
    ])->assertStatus(201);

    $this->postJson('/api/create-voucher', [
        'date_issued' => $yesterday,
        'product_id' => $product->id,
        'qty' => 1,
        'price' => 35000,
    ])->assertStatus(201);

    $this->postJson('/api/create-deposit', [
        'date_issued' => $yesterday,
        'cost' => 10000,
        'price' => 12000,
    ])->assertStatus(201);

    $this->postJson('/api/create-mutation', [
        'date_issued' => $yesterday,
        'debt_id' => $this->bankDest->id,
        'cred_id' => $this->bankSource->id,
        'amount' => 50000,
        'trx_type' => 'Mutasi Kas',
    ])->assertStatus(201);
});
