<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\EmployeeScheduleSwap;
use App\Models\LogActivity;
use App\Models\User;
use App\Notifications\SendPushNotification;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class EmployeeScheduleSwapController extends Controller
{
    private function isAdmin(?User $user): bool
    {
        return in_array($user?->role, ['Super Admin', 'Administrator'], true);
    }

    private function getCurrentEmployeeId(?User $user): ?int
    {
        if (! $user) {
            return null;
        }
        $user->loadMissing('contact.employee');

        return $user->contact?->employee?->id ? (int) $user->contact->employee->id : null;
    }

    private function formatDateIndo(string $dateStr): string
    {
        return Carbon::parse($dateStr)->locale('id')->translatedFormat('l, d M Y');
    }

    private function recordLogActivity(?User $actor, string $activity, string $description): void
    {
        if (! $actor) {
            return;
        }

        try {
            LogActivity::create([
                'user_id'      => $actor->id,
                'warehouse_id' => $actor->warehouse_id ?? 1,
                'activity'     => $activity,
                'description'  => $description,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed recording schedule swap LogActivity: ' . $e->getMessage());
        }
    }

    /**
     * Daftar pengajuan tukar libur (Admin melihat semua, Karyawan melihat yang melibatkan dirinya).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $todayStr = Carbon::today()->toDateString();

        // Batalkan otomatis pengajuan gantung yang tanggal liburnya sudah lewat dari hari ini
        EmployeeScheduleSwap::whereIn('status', ['pending_peer', 'waiting_admin'])
            ->where(function ($q) use ($todayStr) {
                $q->whereDate('requester_date', '<', $todayStr)
                    ->orWhereDate('target_date', '<', $todayStr);
            })
            ->update(['status' => 'cancelled']);

        $query = EmployeeScheduleSwap::with([
            'requesterEmployee.contact:id,name',
            'targetEmployee.contact:id,name',
            'approver:id,name',
        ]);

        if (! $this->isAdmin($user)) {
            $myEmpId = $this->getCurrentEmployeeId($user);
            if (! $myEmpId) {
                return response()->json(['success' => true, 'data' => []]);
            }

            $query->where(function ($q) use ($myEmpId) {
                $q->where('requester_employee_id', $myEmpId)
                    ->orWhere('target_employee_id', $myEmpId);
            });
        }

        $swaps = $query
            ->orderByRaw("CASE WHEN status IN ('waiting_admin', 'pending_peer') THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'data'    => $swaps,
        ]);
    }

    /**
     * Buat pengajuan tukar hari libur baru.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);
        $myEmpId = $this->getCurrentEmployeeId($user);

        $validated = $request->validate([
            'requester_employee_id' => 'nullable|exists:employees,id',
            'requester_schedule_id' => 'required|exists:employee_schedules,id',
            'target_employee_id'    => 'required|exists:employees,id',
            'target_schedule_id'    => 'required|exists:employee_schedules,id|different:requester_schedule_id',
            'reason'                => 'nullable|string|max:255',
        ]);

        $requesterEmpId = $isAdmin && ! empty($validated['requester_employee_id'])
            ? (int) $validated['requester_employee_id']
            : $myEmpId;

        if (! $requesterEmpId) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda belum terhubung dengan data karyawan aktif.',
            ], 422);
        }

        $targetEmpId = (int) $validated['target_employee_id'];
        if ($requesterEmpId === $targetEmpId) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat menukar jadwal libur dengan diri sendiri.',
            ], 422);
        }

        // Cegah pengajuan baru bila salah satu karyawan masih memiliki proses penukaran yang sedang berjalan
        $ongoingEmployeeSwap = EmployeeScheduleSwap::whereIn('status', ['pending_peer', 'waiting_admin'])
            ->where(function ($q) use ($requesterEmpId, $targetEmpId) {
                $q->whereIn('requester_employee_id', [$requesterEmpId, $targetEmpId])
                    ->orWhereIn('target_employee_id', [$requesterEmpId, $targetEmpId]);
            })
            ->exists();

        if ($ongoingEmployeeSwap) {
            return response()->json([
                'success' => false,
                'message' => 'Masih ada proses penukaran hari libur yang sedang berjalan. Selesaikan atau batalkan terlebih dahulu.',
            ], 422);
        }

        $requesterEmp = Employee::with(['contact:id,name', 'user'])->find($requesterEmpId);
        $targetEmp = Employee::with(['contact:id,name', 'user'])->find($targetEmpId);

        if ($requesterEmp?->status !== 'active' || $targetEmp?->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Tukar libur hanya berlaku untuk karyawan yang masih aktif.',
            ], 422);
        }

        $reqSchedule = EmployeeSchedule::find($validated['requester_schedule_id']);
        $targetSchedule = EmployeeSchedule::find($validated['target_schedule_id']);

        if (
            ! $reqSchedule ||
            ! $targetSchedule ||
            (int) $reqSchedule->employee_id !== $requesterEmpId ||
            (int) $targetSchedule->employee_id !== $targetEmpId
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Jadwal libur yang dipilih tidak sesuai dengan pemiliknya.',
            ], 422);
        }

        if ($reqSchedule->type !== 'weekly_off' || $targetSchedule->type !== 'weekly_off') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya jadwal bertipe Libur Mingguan yang dapat ditukar.',
            ], 422);
        }

        $reqDate = Carbon::parse($reqSchedule->date)->toDateString();
        $targetDate = Carbon::parse($targetSchedule->date)->toDateString();
        $todayStr = Carbon::today()->toDateString();

        if ($reqDate === $targetDate) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal libur yang ditukar tidak boleh di hari yang sama.',
            ], 422);
        }

        if ($reqDate < $todayStr || $targetDate < $todayStr) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat menukar jadwal libur yang tanggalnya sudah terlewat.',
            ], 422);
        }

        // Cek apakah salah satu karyawan sudah punya libur/cuti di tanggal tujuan
        $reqHasConflict = EmployeeSchedule::where('employee_id', $requesterEmpId)
            ->whereDate('date', $targetDate)
            ->exists();
        $targetHasConflict = EmployeeSchedule::where('employee_id', $targetEmpId)
            ->whereDate('date', $reqDate)
            ->exists();

        if ($reqHasConflict || $targetHasConflict) {
            return response()->json([
                'success' => false,
                'message' => 'Bentrok jadwal: salah satu karyawan sudah memiliki jadwal libur/cuti di tanggal tujuan.',
            ], 422);
        }

        $isSameDay = ($reqDate === $todayStr || $targetDate === $todayStr);

        $swap = EmployeeScheduleSwap::create([
            'requester_employee_id' => $requesterEmpId,
            'target_employee_id'    => $targetEmpId,
            'requester_schedule_id' => $reqSchedule->id,
            'target_schedule_id'    => $targetSchedule->id,
            'requester_date'        => $reqDate,
            'target_date'           => $targetDate,
            'reason'                => $validated['reason'] ?? null,
            'status'                => 'pending_peer',
            // Jika pengajuan Hari-H ini dibuat langsung oleh Admin/Super Admin, tandai sudah disetujui Admin
            'approved_by'           => ($isSameDay && $isAdmin) ? $user->id : null,
            'admin_responded_at'    => ($isSameDay && $isAdmin) ? now() : null,
        ]);

        $swap->load([
            'requesterEmployee.contact:id,name',
            'targetEmployee.contact:id,name',
            'approver:id,name',
        ]);

        $reqName = $requesterEmp->contact?->name ?? 'Karyawan';
        $targetName = $targetEmp->contact?->name ?? 'Rekan';

        // Catat ke tabel log_activities
        $this->recordLogActivity(
            $user,
            'Request Schedule Swap',
            sprintf(
                'Swap #%d: %s (%s) mengajukan tukar libur dengan %s (%s)%s',
                $swap->id,
                $reqName,
                $reqDate,
                $targetName,
                $targetDate,
                $swap->reason ? " | Alasan: {$swap->reason}" : ''
            )
        );

        // Kirim notifikasi ke KEDUA belah pihak (Pemohon & Rekan Tujuan)
        try {
            $reqUser = $requesterEmp->user;
            $targetUser = $targetEmp->user;
            $sameDayNote = $isSameDay ? ' (Hari-H: perlu persetujuan Admin setelah rekan setuju)' : '';

            if ($targetUser) {
                $targetUser->notify(new SendPushNotification(
                    '🔄 Permintaan Tukar Hari Libur',
                    sprintf(
                        '%s mengajak tukar libur %s dengan jadwal libur Anda %s.%s',
                        $reqName,
                        $this->formatDateIndo($reqDate),
                        $this->formatDateIndo($targetDate),
                        $sameDayNote
                    ),
                    [
                        'type'    => 'warning',
                        'event'   => 'schedule_swap_request',
                        'swap_id' => (string) $swap->id,
                    ]
                ));
            }

            if ($reqUser) {
                $reqUser->notify(new SendPushNotification(
                    '📤 Pengajuan Tukar Libur Terkirim',
                    sprintf(
                        'Pengajuan tukar libur Anda (%s) dengan %s (%s) telah dikirim dan menunggu konfirmasi.%s',
                        $this->formatDateIndo($reqDate),
                        $targetName,
                        $this->formatDateIndo($targetDate),
                        $sameDayNote
                    ),
                    [
                        'type'    => 'info',
                        'event'   => 'schedule_swap_sent',
                        'swap_id' => (string) $swap->id,
                    ]
                ));
            }
        } catch (\Throwable $e) {
            Log::error('Failed sending schedule swap request notification: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => $isSameDay
                ? 'Pengajuan tukar Hari-H dikirim! Menunggu konfirmasi rekan & persetujuan Admin.'
                : 'Pengajuan tukar libur dikirim! Menunggu konfirmasi dari rekan.',
            'data'    => $swap,
        ], 201);
    }

    /**
     * Konfirmasi Terima / Tolak oleh karyawan yang diajak tukar (1 lapis, kecuali Hari-H butuh Admin).
     */
    public function respond(Request $request, EmployeeScheduleSwap $swap)
    {
        $user = $request->user();
        $myEmpId = $this->getCurrentEmployeeId($user);

        $validated = $request->validate([
            'action' => 'required|in:accept,reject',
        ]);

        if ($swap->status !== 'pending_peer') {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan tukar libur ini sudah tidak dalam status menunggu konfirmasi rekan.',
            ], 422);
        }

        if (! $myEmpId || (int) $swap->target_employee_id !== $myEmpId) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya karyawan tujuan yang dapat mengonfirmasi permintaan ini.',
            ], 403);
        }

        $swap->load([
            'requesterEmployee.contact:id,name',
            'requesterEmployee.user',
            'targetEmployee.contact:id,name',
            'targetEmployee.user',
        ]);
        $reqName = $swap->requesterEmployee?->contact?->name ?? 'Karyawan';
        $targetName = $swap->targetEmployee?->contact?->name ?? 'Rekan';
        $reqUser = $swap->requesterEmployee?->user;
        $targetUser = $swap->targetEmployee?->user;

        if ($validated['action'] === 'reject') {
            $swap->update([
                'status'            => 'rejected',
                'peer_responded_at' => now(),
            ]);

            $this->recordLogActivity(
                $user,
                'Reject Schedule Swap',
                sprintf('Swap #%d: %s menolak permintaan tukar libur dari %s (%s <-> %s)', $swap->id, $targetName, $reqName, $swap->requester_date, $swap->target_date)
            );

            try {
                if ($reqUser) {
                    $reqUser->notify(new SendPushNotification(
                        '❌ Tukar Libur Ditolak',
                        sprintf(
                            '%s menolak permintaan tukar libur (%s ↔ %s).',
                            $targetName,
                            $this->formatDateIndo($swap->requester_date),
                            $this->formatDateIndo($swap->target_date)
                        ),
                        ['type' => 'danger', 'event' => 'schedule_swap_rejected', 'swap_id' => (string) $swap->id]
                    ));
                }

                if ($targetUser) {
                    $targetUser->notify(new SendPushNotification(
                        '❌ Permintaan Tukar Libur Ditolak',
                        sprintf(
                            'Anda telah menolak permintaan tukar libur dari %s (%s ↔ %s).',
                            $reqName,
                            $this->formatDateIndo($swap->requester_date),
                            $this->formatDateIndo($swap->target_date)
                        ),
                        ['type' => 'info', 'event' => 'schedule_swap_rejected', 'swap_id' => (string) $swap->id]
                    ));
                }
            } catch (\Throwable $e) {
                Log::error('Swap reject notif error: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Permintaan tukar libur telah ditolak.',
                'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
            ]);
        }

        // Action === 'accept'
        $todayStr = Carbon::today()->toDateString();
        if ($swap->requester_date < $todayStr || $swap->target_date < $todayStr) {
            $swap->update(['status' => 'cancelled']);

            return response()->json([
                'success' => false,
                'message' => 'Tanggal libur sudah terlewat sehingga pengajuan dibatalkan.',
            ], 422);
        }

        $isSameDay = ($swap->requester_date === $todayStr || $swap->target_date === $todayStr);

        // Jika Hari-H dan belum di-approve oleh Administrator / Super Admin -> masuk waiting_admin
        if ($isSameDay && empty($swap->approved_by)) {
            $swap->update([
                'status'            => 'waiting_admin',
                'peer_responded_at' => now(),
            ]);

            $this->recordLogActivity(
                $user,
                'Confirm Schedule Swap (Waiting Admin)',
                sprintf('Swap #%d: %s menyetujui tukar libur Hari-H dengan %s (%s <-> %s). Menunggu persetujuan Admin.', $swap->id, $targetName, $reqName, $swap->requester_date, $swap->target_date)
            );

            try {
                if ($reqUser) {
                    $reqUser->notify(new SendPushNotification(
                        '⏳ Rekan Setuju • Menunggu Admin (Hari-H)',
                        sprintf(
                            '%s menyetujui tukar libur Hari-H (%s ↔ %s). Menunggu persetujuan Administrator / Super Admin.',
                            $targetName,
                            $this->formatDateIndo($swap->requester_date),
                            $this->formatDateIndo($swap->target_date)
                        ),
                        ['type' => 'warning', 'event' => 'schedule_swap_waiting_admin', 'swap_id' => (string) $swap->id]
                    ));
                }

                if ($targetUser) {
                    $targetUser->notify(new SendPushNotification(
                        '⏳ Konfirmasi Terkirim • Menunggu Admin (Hari-H)',
                        sprintf(
                            'Anda telah menyetujui tukar libur Hari-H dengan %s (%s ↔ %s). Menunggu persetujuan Administrator / Super Admin.',
                            $reqName,
                            $this->formatDateIndo($swap->requester_date),
                            $this->formatDateIndo($swap->target_date)
                        ),
                        ['type' => 'warning', 'event' => 'schedule_swap_waiting_admin', 'swap_id' => (string) $swap->id]
                    ));
                }

                $admins = User::whereIn('role', ['Super Admin', 'Administrator'])->get();
                if ($admins->isNotEmpty()) {
                    Notification::send($admins, new SendPushNotification(
                        '⚠️ Persetujuan Tukar Libur Hari-H',
                        sprintf(
                            '%s (%s) & %s (%s) sepakat bertukar libur di Hari-H. Mohon tinjau & setujui di menu Jadwal Libur.',
                            $reqName,
                            $this->formatDateIndo($swap->requester_date),
                            $targetName,
                            $this->formatDateIndo($swap->target_date)
                        ),
                        ['type' => 'warning', 'event' => 'schedule_swap_waiting_admin', 'swap_id' => (string) $swap->id]
                    ));
                }
            } catch (\Throwable $e) {
                Log::error('Swap waiting admin notif error: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Anda telah menyetujui! Karena ini tukar di Hari-H, menunggu persetujuan Administrator / Super Admin.',
                'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
            ]);
        }

        // Bukan Hari-H (H-1 ke atas) atau sudah pre-approved Admin -> langsung eksekusi 1 lapis!
        $execError = $this->executeSwap($swap, $reqName, $targetName);
        if ($execError) {
            return $execError;
        }

        $this->recordLogActivity(
            $user,
            'Approved Schedule Swap',
            sprintf('Swap #%d: Tukar libur berhasil dikonfirmasi antara %s (%s -> %s) dan %s (%s -> %s)', $swap->id, $reqName, $swap->requester_date, $swap->target_date, $targetName, $swap->target_date, $swap->requester_date)
        );

        try {
            if ($reqUser) {
                $reqUser->notify(new SendPushNotification(
                    '✅ Tukar Hari Libur Berhasil',
                    sprintf(
                        '%s menyetujui tukar libur! Jadwal libur Anda berpindah dari %s ke %s.',
                        $targetName,
                        $this->formatDateIndo($swap->requester_date),
                        $this->formatDateIndo($swap->target_date)
                    ),
                    ['type' => 'success', 'event' => 'schedule_swap_approved', 'swap_id' => (string) $swap->id]
                ));
            }

            if ($targetUser) {
                $targetUser->notify(new SendPushNotification(
                    '✅ Tukar Hari Libur Berhasil',
                    sprintf(
                        'Tukar libur dengan %s berhasil! Jadwal libur Anda berpindah dari %s ke %s.',
                        $reqName,
                        $this->formatDateIndo($swap->target_date),
                        $this->formatDateIndo($swap->requester_date)
                    ),
                    ['type' => 'success', 'event' => 'schedule_swap_approved', 'swap_id' => (string) $swap->id]
                ));
            }

            $admins = User::whereIn('role', ['Super Admin', 'Administrator'])->get();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new SendPushNotification(
                    '🔄 Info Tukar Jadwal Libur',
                    sprintf(
                        '%s (%s) bertukar jadwal libur dengan %s (%s).',
                        $reqName,
                        $this->formatDateIndo($swap->requester_date),
                        $targetName,
                        $this->formatDateIndo($swap->target_date)
                    ),
                    ['type' => 'info', 'event' => 'schedule_swap_approved', 'swap_id' => (string) $swap->id]
                ));
            }
        } catch (\Throwable $e) {
            Log::error('Swap approved notif error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Tukar hari libur berhasil dikonfirmasi dan jadwal otomatis diperbarui!',
            'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
        ]);
    }

    /**
     * Persetujuan / Penolakan oleh Administrator atau Super Admin (khususnya untuk pengajuan Hari-H).
     */
    public function adminRespond(Request $request, EmployeeScheduleSwap $swap)
    {
        $user = $request->user();
        if (! $this->isAdmin($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Hanya Administrator dan Super Admin yang dapat menyetujui tukar libur Hari-H.',
            ], 403);
        }

        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
        ]);

        if (! in_array($swap->status, ['waiting_admin', 'pending_peer'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Status pengajuan ini sudah selesai diproses.',
            ], 422);
        }

        $swap->load([
            'requesterEmployee.contact:id,name',
            'requesterEmployee.user',
            'targetEmployee.contact:id,name',
            'targetEmployee.user',
        ]);
        $reqName = $swap->requesterEmployee?->contact?->name ?? 'Karyawan';
        $targetName = $swap->targetEmployee?->contact?->name ?? 'Rekan';
        $reqUser = $swap->requesterEmployee?->user;
        $targetUser = $swap->targetEmployee?->user;
        $recipients = collect([$reqUser, $targetUser])->filter();

        if ($validated['action'] === 'reject') {
            $swap->update([
                'status'             => 'rejected',
                'approved_by'        => $user->id,
                'admin_responded_at' => now(),
            ]);

            $this->recordLogActivity(
                $user,
                'Admin Reject Schedule Swap',
                sprintf('Swap #%d: Admin %s menolak tukar libur antara %s (%s) dan %s (%s)', $swap->id, $user->name, $reqName, $swap->requester_date, $targetName, $swap->target_date)
            );

            try {
                if ($recipients->isNotEmpty()) {
                    Notification::send($recipients, new SendPushNotification(
                        '❌ Tukar Libur Hari-H Ditolak Admin',
                        sprintf(
                            'Pengajuan tukar libur (%s ↔ %s) antara %s & %s ditolak oleh %s.',
                            $this->formatDateIndo($swap->requester_date),
                            $this->formatDateIndo($swap->target_date),
                            $reqName,
                            $targetName,
                            $user->name
                        ),
                        ['type' => 'danger', 'event' => 'schedule_swap_rejected', 'swap_id' => (string) $swap->id]
                    ));
                }
            } catch (\Throwable $e) {
                Log::error('Admin reject swap notif error: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan tukar libur telah ditolak.',
                'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
            ]);
        }

        if ($swap->status !== 'waiting_admin') {
            return response()->json([
                'success' => false,
                'message' => 'Rekan tujuan belum mengonfirmasi persetujuan tukar libur ini.',
            ], 422);
        }

        $todayStr = Carbon::today()->toDateString();
        if ($swap->requester_date < $todayStr || $swap->target_date < $todayStr) {
            $swap->update(['status' => 'cancelled']);

            return response()->json([
                'success' => false,
                'message' => 'Tanggal libur sudah terlewat sehingga tidak dapat disetujui.',
            ], 422);
        }

        $execError = $this->executeSwap($swap, $reqName, $targetName, $user->id);
        if ($execError) {
            return $execError;
        }

        $this->recordLogActivity(
            $user,
            'Admin Approve Schedule Swap',
            sprintf('Swap #%d: Admin %s menyetujui tukar libur Hari-H antara %s (%s -> %s) dan %s (%s -> %s)', $swap->id, $user->name, $reqName, $swap->requester_date, $swap->target_date, $targetName, $swap->target_date, $swap->requester_date)
        );

        try {
            if ($reqUser) {
                $reqUser->notify(new SendPushNotification(
                    '✅ Tukar Libur Hari-H Disetujui Admin',
                    sprintf(
                        'Disetujui oleh %s! Jadwal libur Anda berpindah dari %s ke %s (bertukar dgn %s).',
                        $user->name,
                        $this->formatDateIndo($swap->requester_date),
                        $this->formatDateIndo($swap->target_date),
                        $targetName
                    ),
                    ['type' => 'success', 'event' => 'schedule_swap_approved', 'swap_id' => (string) $swap->id]
                ));
            }

            if ($targetUser) {
                $targetUser->notify(new SendPushNotification(
                    '✅ Tukar Libur Hari-H Disetujui Admin',
                    sprintf(
                        'Disetujui oleh %s! Jadwal libur Anda berpindah dari %s ke %s (bertukar dgn %s).',
                        $user->name,
                        $this->formatDateIndo($swap->target_date),
                        $this->formatDateIndo($swap->requester_date),
                        $reqName
                    ),
                    ['type' => 'success', 'event' => 'schedule_swap_approved', 'swap_id' => (string) $swap->id]
                ));
            }
        } catch (\Throwable $e) {
            Log::error('Admin approve swap notif error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Tukar libur Hari-H berhasil disetujui dan jadwal telah diperbarui!',
            'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
        ]);
    }

    /**
     * Pembatalan pengajuan oleh pengaju atau Admin.
     */
    public function cancel(Request $request, EmployeeScheduleSwap $swap)
    {
        $user = $request->user();
        $myEmpId = $this->getCurrentEmployeeId($user);

        if (! in_array($swap->status, ['pending_peer', 'waiting_admin'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Pengajuan ini sudah tidak dapat dibatalkan.',
            ], 422);
        }

        if (! $this->isAdmin($user) && (int) $swap->requester_employee_id !== (int) $myEmpId) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses untuk membatalkan pengajuan ini.',
            ], 403);
        }

        $swap->load([
            'requesterEmployee.contact:id,name',
            'requesterEmployee.user',
            'targetEmployee.contact:id,name',
            'targetEmployee.user',
        ]);
        $reqName = $swap->requesterEmployee?->contact?->name ?? 'Karyawan';
        $targetName = $swap->targetEmployee?->contact?->name ?? 'Rekan';
        $recipients = collect([$swap->requesterEmployee?->user, $swap->targetEmployee?->user])->filter();

        $swap->update(['status' => 'cancelled']);

        $this->recordLogActivity(
            $user,
            'Cancel Schedule Swap',
            sprintf('Swap #%d: Pengajuan tukar libur antara %s (%s) dan %s (%s) dibatalkan oleh %s', $swap->id, $reqName, $swap->requester_date, $targetName, $swap->target_date, $user->name)
        );

        try {
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, new SendPushNotification(
                    '🚫 Pengajuan Tukar Libur Dibatalkan',
                    sprintf(
                        'Pengajuan tukar libur antara %s (%s) & %s (%s) telah dibatalkan oleh %s.',
                        $reqName,
                        $this->formatDateIndo($swap->requester_date),
                        $targetName,
                        $this->formatDateIndo($swap->target_date),
                        $user->name
                    ),
                    ['type' => 'info', 'event' => 'schedule_swap_cancelled', 'swap_id' => (string) $swap->id]
                ));
            }
        } catch (\Throwable $e) {
            Log::error('Cancel swap notif error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan tukar libur berhasil dibatalkan.',
            'data'    => $swap->fresh(['requesterEmployee.contact:id,name', 'targetEmployee.contact:id,name', 'approver:id,name']),
        ]);
    }

    /**
     * Eksekusi pertukaran tanggal pada tabel employee_schedules secara atomic.
     */
    private function executeSwap(EmployeeScheduleSwap $swap, string $reqName, string $targetName, ?int $approverUserId = null)
    {
        return DB::transaction(function () use ($swap, $reqName, $targetName, $approverUserId) {
            $reqSchedule = EmployeeSchedule::lockForUpdate()->find($swap->requester_schedule_id);
            $targetSchedule = EmployeeSchedule::lockForUpdate()->find($swap->target_schedule_id);

            if (! $reqSchedule || ! $targetSchedule) {
                $swap->update(['status' => 'cancelled']);

                return response()->json([
                    'success' => false,
                    'message' => 'Salah satu jadwal asli sudah dihapus, pengajuan dibatalkan.',
                ], 422);
            }

            if (
                Carbon::parse($reqSchedule->date)->toDateString() !== $swap->requester_date ||
                Carbon::parse($targetSchedule->date)->toDateString() !== $swap->target_date
            ) {
                $swap->update(['status' => 'cancelled']);

                return response()->json([
                    'success' => false,
                    'message' => 'Jadwal asli telah berubah sebelumnya, silakan ajukan ulang.',
                ], 422);
            }

            // Pastikan tidak terjadi duplikasi di tanggal tujuan
            $reqConflict = EmployeeSchedule::where('employee_id', $swap->requester_employee_id)
                ->whereDate('date', $swap->target_date)
                ->where('id', '!=', $reqSchedule->id)
                ->exists();
            $targetConflict = EmployeeSchedule::where('employee_id', $swap->target_employee_id)
                ->whereDate('date', $swap->requester_date)
                ->where('id', '!=', $targetSchedule->id)
                ->exists();

            if ($reqConflict || $targetConflict) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal menukar karena terdapat bentrok jadwal baru pada tanggal tujuan.',
                ], 422);
            }

            // Tukar tanggal libur masing-masing
            $reqSchedule->update([
                'date'  => $swap->target_date,
                'title' => "Libur Mingguan (Tukar dgn {$targetName})",
            ]);

            $targetSchedule->update([
                'date'  => $swap->requester_date,
                'title' => "Libur Mingguan (Tukar dgn {$reqName})",
            ]);

            $swap->update([
                'status'             => 'approved',
                'peer_responded_at'  => $swap->peer_responded_at ?? now(),
                'approved_by'        => $approverUserId ?? $swap->approved_by,
                'admin_responded_at' => $approverUserId ? now() : $swap->admin_responded_at,
            ]);

            return null;
        });
    }
}
