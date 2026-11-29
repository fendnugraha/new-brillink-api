<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeWarning;
use App\Notifications\SendPushNotification;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EmployeeWarningController extends Controller
{
    /**
     * Display a listing of employee warnings (supports ?employee_id=).
     */
    public function index(Request $request)
    {
        $query = EmployeeWarning::with('issuer:id,name')
            ->orderByDesc('issued_date')
            ->orderByDesc('id');

        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->query('employee_id'));
        }

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        if (!in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat menerbitkan Surat Peringatan.',
            ], 403);
        }

        $validated = $request->validate([
            'employee_id'     => 'required|exists:employees,id',
            'level'           => 'required|in:SP1,SP2,SP3',
            'issued_date'     => 'required|date',
            'expired_date'    => 'nullable|date|after_or_equal:issued_date',
            'duration_months' => 'nullable|integer|min:1|max:24',
            'reason'          => 'required|string',
        ]);

        $issuedDate = Carbon::parse($validated['issued_date'])->toDateString();
        $expiredDate = !empty($validated['expired_date'])
            ? Carbon::parse($validated['expired_date'])->toDateString()
            : Carbon::parse($issuedDate)->addMonths((int) ($validated['duration_months'] ?? 3))->toDateString();

        $isActive = Carbon::parse($expiredDate)->startOfDay()->gte(Carbon::today());

        DB::beginTransaction();
        try {
            $sp = EmployeeWarning::create([
                'employee_id'  => $validated['employee_id'],
                'issued_by'    => auth()->id(),
                'level'        => $validated['level'],
                'issued_date'  => $issuedDate,
                'expired_date' => $expiredDate,
                'reason'       => $validated['reason'],
                'is_active'    => $isActive,
            ]);

            $sp->load('issuer:id,name');

            DB::commit();

            // Send Push Notification (Setelah DB Commit)
            try {
                $emp = Employee::with('user')->find($validated['employee_id']);
                $empUser = $emp?->user;

                if ($empUser?->fcm_token) {
                    $empUser->notify(new SendPushNotification(
                        'Surat Peringatan',
                        'Kamu memiliki surat peringatan level ' . $sp->level . ' No: ' . $sp->letter_number,
                        [
                            'employee_warning_id' => (string) $sp->id,
                            'type' => 'employee_warnings',
                        ]
                    ));
                } else {
                    Log::warning("FCM Warning Skipped: Employee ID {$validated['employee_id']} has no valid user/FCM token.");
                }
            } catch (\Exception $e) {
                Log::error('FCM Employee Warning Notification Error: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Surat Peringatan berhasil diterbitkan',
                'data'    => $sp,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Store Employee Warning Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Gagal menerbitkan Surat Peringatan',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage (termasuk edit durasi / expired_date).
     */
    public function update(Request $request, EmployeeWarning $employeeWarning)
    {
        if (!in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat mengubah Surat Peringatan.',
            ], 403);
        }

        $validated = $request->validate([
            'level'        => 'sometimes|required|in:SP1,SP2,SP3',
            'issued_date'  => 'sometimes|required|date',
            'expired_date' => 'required|date',
            'reason'       => 'sometimes|required|string',
            'is_active'    => 'nullable|boolean',
        ]);

        $issuedDate = isset($validated['issued_date'])
            ? Carbon::parse($validated['issued_date'])->toDateString()
            : Carbon::parse($employeeWarning->issued_date)->toDateString();

        $expiredDate = Carbon::parse($validated['expired_date'])->toDateString();

        if ($expiredDate < $issuedDate) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal berakhir SP tidak boleh lebih awal dari tanggal terbit.',
            ], 422);
        }

        $notExpiredYet = Carbon::parse($expiredDate)->startOfDay()->gte(Carbon::today());
        $isActive = array_key_exists('is_active', $validated) && $validated['is_active'] !== null
            ? ((bool) $validated['is_active'] && $notExpiredYet)
            : $notExpiredYet;

        $employeeWarning->update([
            'level'        => $validated['level'] ?? $employeeWarning->level,
            'issued_date'  => $issuedDate,
            'expired_date' => $expiredDate,
            'reason'       => $validated['reason'] ?? $employeeWarning->reason,
            'is_active'    => $isActive,
        ]);

        $employeeWarning->load('issuer:id,name');

        return response()->json([
            'success' => true,
            'message' => 'Surat Peringatan berhasil diperbarui.',
            'data'    => $employeeWarning,
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(EmployeeWarning $employeeWarning)
    {
        if (!in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat menghapus Surat Peringatan.',
            ], 403);
        }

        $employeeWarning->update(['is_active' => false]);
        $employeeWarning->delete();

        return response()->json([
            'success' => true,
            'message' => 'Surat Peringatan berhasil dihapus.',
        ]);
    }
}
