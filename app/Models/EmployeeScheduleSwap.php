<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'requester_employee_id',
    'target_employee_id',
    'requester_schedule_id',
    'target_schedule_id',
    'requester_date',
    'target_date',
    'reason',
    'status',
    'peer_responded_at',
    'approved_by',
    'admin_responded_at',
])]
class EmployeeScheduleSwap extends Model
{
    protected function casts(): array
    {
        return [
            'peer_responded_at' => 'datetime',
            'admin_responded_at' => 'datetime',
        ];
    }

    public function requesterEmployee()
    {
        return $this->belongsTo(Employee::class, 'requester_employee_id');
    }

    public function targetEmployee()
    {
        return $this->belongsTo(Employee::class, 'target_employee_id');
    }

    public function requesterSchedule()
    {
        return $this->belongsTo(EmployeeSchedule::class, 'requester_schedule_id');
    }

    public function targetSchedule()
    {
        return $this->belongsTo(EmployeeSchedule::class, 'target_schedule_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
