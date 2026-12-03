<?php

namespace App\Http\Controllers;

use App\Models\EmployeeSchedule;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;

class EmployeeScheduleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = EmployeeSchedule::with([
            'employee.contact:id,name,user_id',
            'employee.user.warehouse:id,name,warehouse_zone_id',
            'employee.user.warehouse.zone:id,zone_name',
        ]);

        if ($request->filled('employee_id')) {
            $employeeId = (int) $request->query('employee_id');
            $includeCompanyEvents = filter_var($request->query('include_company_events', false), FILTER_VALIDATE_BOOLEAN);

            $query->where(function ($q) use ($employeeId, $includeCompanyEvents) {
                $q->where('employee_id', $employeeId);
                if ($includeCompanyEvents) {
                    $q->orWhere('type', 'company_event');
                }
            });
        }

        $employeeSchedules = $query->orderBy('date', 'asc')->get();

        return response()->json($employeeSchedules);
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
        if (! in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat membuat jadwal/event.',
            ], 403);
        }

        $validated = $request->validate([
            'type' => 'required|in:weekly_off,leave,company_event',
            'employee_id' => 'required_if:type,weekly_off,leave|nullable|exists:employees,id',
            'date' => 'required_without:dates|nullable|date',
            'end_date' => 'nullable|date|after_or_equal:date',
            'dates' => 'nullable|array|min:1|max:62',
            'dates.*' => 'required|date',
            'title' => 'nullable|string|max:255',
            'status' => 'nullable|in:pending,approved,rejected',
        ]);

        $type = $validated['type'];
        $employeeId = $type === 'company_event' ? null : ($validated['employee_id'] ?? null);
        $status = $validated['status'] ?? 'approved';
        $approvedBy = $status === 'approved' ? auth()->id() : null;

        $defaultTitles = [
            'weekly_off' => 'Libur Mingguan',
            'leave' => 'Cuti',
            'company_event' => 'Event Perusahaan',
        ];
        $title = isset($validated['title']) && trim($validated['title']) !== ''
            ? trim($validated['title'])
            : ($defaultTitles[$type] ?? null);

        // Kumpulkan daftar tanggal yang akan disimpan (1 tanggal, rentang tanggal, atau multi-tanggal)
        $targetDates = [];
        if (! empty($validated['dates']) && is_array($validated['dates'])) {
            foreach ($validated['dates'] as $d) {
                $targetDates[] = Carbon::parse($d)->format('Y-m-d');
            }
        } else {
            $start = Carbon::parse($validated['date'])->startOfDay();
            $end = ! empty($validated['end_date'])
                ? Carbon::parse($validated['end_date'])->startOfDay()
                : $start->copy();

            if ($start->diffInDays($end) > 62) {
                return response()->json([
                    'success' => false,
                    'message' => 'Rentang tanggal maksimal 62 hari dalam sekali input.',
                ], 422);
            }

            foreach (CarbonPeriod::create($start, $end) as $day) {
                $targetDates[] = $day->format('Y-m-d');
            }
        }

        $targetDates = array_values(array_unique($targetDates));
        sort($targetDates);

        $savedSchedules = [];
        foreach ($targetDates as $dateStr) {
            if ($employeeId) {
                $schedule = EmployeeSchedule::updateOrCreate(
                    [
                        'employee_id' => $employeeId,
                        'date' => $dateStr,
                    ],
                    [
                        'end_date' => null,
                        'type' => $type,
                        'title' => $title,
                        'status' => $status,
                        'approved_by' => $approvedBy,
                    ]
                );
            } else {
                $schedule = EmployeeSchedule::create([
                    'employee_id' => null,
                    'date' => $dateStr,
                    'end_date' => null,
                    'type' => $type,
                    'title' => $title,
                    'status' => $status,
                    'approved_by' => $approvedBy,
                ]);
            }

            $schedule->load([
                'employee.contact:id,name,user_id',
                'employee.user.warehouse:id,name,warehouse_zone_id',
                'employee.user.warehouse.zone:id,zone_name',
            ]);
            $savedSchedules[] = $schedule;
        }

        return response()->json([
            'success' => true,
            'message' => count($savedSchedules) > 1
                ? count($savedSchedules).' jadwal/event berhasil disimpan.'
                : 'Jadwal/event berhasil dibuat.',
            'data' => $savedSchedules,
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(EmployeeSchedule $employeeSchedule)
    {
        return response()->json($employeeSchedule);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(EmployeeSchedule $employeeSchedule)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, EmployeeSchedule $employeeSchedule)
    {
        if (! in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat mengubah jadwal/event.',
            ], 403);
        }

        $validated = $request->validate([
            'employee_id' => 'nullable|exists:employees,id',
            'date' => 'required|date',
            'end_date' => 'nullable|date|after:date',
            'type' => 'required|in:weekly_off,leave,company_event',
            'title' => 'nullable|string|max:255',
            'status' => 'required|in:pending,approved,rejected',
            'approved_by' => 'nullable|exists:users,id',
        ]);

        $employeeSchedule->update($validated);

        return response()->json($employeeSchedule);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(EmployeeSchedule $employeeSchedule)
    {
        if (! in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat menghapus jadwal/event.',
            ], 403);
        }

        $employeeSchedule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Jadwal/event berhasil dihapus.',
        ], 200);
    }

    public function importExcel(Request $request)
    {
        if (! in_array(auth()->user()?->role, ['Super Admin', 'Administrator'])) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Super Admin dan Administrator yang dapat mengimport jadwal.',
            ], 403);
        }

        $request->validate([
            'schedules' => 'required|array',
            'schedules.*.employee_id' => 'nullable|exists:employees,id',
            'schedules.*.date' => 'required|date',
            'schedules.*.type' => 'required|in:weekly_off,leave,company_event',
        ]);

        foreach ($request->schedules as $item) {
            EmployeeSchedule::updateOrCreate(
                [
                    'employee_id' => $item['employee_id'],
                    'date' => $item['date'],
                ],
                [
                    'type' => $item['type'],
                    'title' => $item['title'] ?? null,
                    'status' => $item['status'] ?? 'approved',
                ]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil diimport ke database.',
        ]);
    }
}
