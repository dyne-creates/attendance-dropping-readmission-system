<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A student's request to return after being dropped (FR-05). Always
 * tied to exactly one DroppingTransaction — a student must be dropped
 * before they can readmit, enforced by the required `drop_id` FK.
 */
class ReadmissionRequest extends Model
{
    use HasFactory;

    public const OUTCOME_APPROVED = 'approved';

    public const OUTCOME_REJECTED = 'rejected';

    public const OUTCOME_EXCUSED = 'excused';

    public const OUTCOME_NOT_EXCUSED = 'not_excused';

    public const REASONS = [
        'dental_medical' => 'Dental and medical concerns',
        'mental_health' => 'Mental health concerns',
        'technology_connectivity' => 'Technology and connectivity issues',
        'scheduling_admin' => 'Scheduling and administrative conflicts',
        'personal_family' => 'Personal and family emergencies',
        'tardiness_time' => 'Tardiness and time management',
        'disciplinary_sanction' => 'Disciplinary sanction',
        'other' => 'Other',
    ];

    protected $primaryKey = 'readmission_id';

    protected $fillable = [
        'drop_id',
        'attempt_number',
        'processed_by',
        'reason_code',
        'reason_details',
        'rejection_reason',
        'outcome',
        'excused_from',
        'excused_through',
        'excused_dates',
        'excused_hours_deducted',
        'correction_requested_at',
        'policy_acknowledged_at',
        'channel',
        // 'pending' | 'approved' | 'rejected' — defaults to 'pending'
        'status',
        'notice_sent_date',
        'processed_date',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'notice_sent_date' => 'date',
            'processed_date' => 'date',
            'excused_from' => 'date',
            'excused_through' => 'date',
            'excused_dates' => 'array',
            'excused_hours_deducted' => 'decimal:2',
            'correction_requested_at' => 'datetime',
            'policy_acknowledged_at' => 'datetime',
        ];
    }

    public static function reasonLabel(string $reasonCode): string
    {
        return self::REASONS[$reasonCode] ?? ucfirst(str_replace('_', ' ', $reasonCode));
    }

    /**
     * Format a stored readmission status or outcome code for user-facing display.
     */
    public static function statusLabel(?string $value): string
    {
        return match ($value) {
            'pending' => 'Pending',
            self::OUTCOME_APPROVED => 'Approved',
            self::OUTCOME_EXCUSED => 'Excused',
            self::OUTCOME_NOT_EXCUSED => 'Not excused',
            self::OUTCOME_REJECTED => 'Rejected',
            null, '' => '',
            default => ucfirst(str_replace('_', ' ', $value)),
        };
    }

    /** The drop event this request is responding to. */
    public function droppingTransaction(): BelongsTo
    {
        return $this->belongsTo(DroppingTransaction::class, 'drop_id', 'drop_id');
    }

    /** The OSA staff member who processed this request, if any. */
    public function processor(): BelongsTo
    {
        return $this->belongsTo(OsaStaff::class, 'processed_by', 'osa_id');
    }

    /** Supporting documents (medical cert, excuse letter) uploaded for this request. */
    public function excuseDocuments(): HasMany
    {
        return $this->hasMany(ExcuseDocument::class, 'readmission_id', 'readmission_id');
    }

    /** Notifications tied to this specific readmission request. */
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'readmission_id', 'readmission_id');
    }
}
