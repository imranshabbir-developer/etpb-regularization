<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Particulars sent by an applicant from step 1 of the guided form, waiting for
 * the district office to call and complete the rest of the application.
 */
class IntakeRequest extends Model
{
    use SoftDeletes;

    public const NEW       = 'NEW';
    public const CONTACTED = 'CONTACTED';
    public const CONVERTED = 'CONVERTED';
    public const CLOSED    = 'CLOSED';

    public const LABELS = [
        self::NEW       => 'New — waiting for a call',
        self::CONTACTED => 'Contacted',
        self::CONVERTED => 'Application created',
        self::CLOSED    => 'Closed',
    ];

    public const TONES = [
        self::NEW       => 'warn',
        self::CONTACTED => 'info',
        self::CONVERTED => 'good',
        self::CLOSED    => 'neutral',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'contacted_at' => 'datetime',
            'converted_at' => 'datetime',
            'closed_at'    => 'datetime',
        ];
    }

    public function applicant(): BelongsTo   { return $this->belongsTo(Applicant::class); }
    public function district(): BelongsTo    { return $this->belongsTo(District::class); }
    public function user(): BelongsTo        { return $this->belongsTo(User::class); }
    public function application(): BelongsTo { return $this->belongsTo(Application::class); }
    public function contactedBy(): BelongsTo { return $this->belongsTo(User::class, 'contacted_by'); }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? $this->status;
    }

    public function statusTone(): string
    {
        return self::TONES[$this->status] ?? 'neutral';
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::NEW, self::CONTACTED], true);
    }

    /** ETPB/{DISTRICT}/REQ/{YYYY}/{SEQ} — sequential per district, per year. */
    public static function nextReferenceNo(int $districtId): string
    {
        $code = District::find($districtId)?->code ?: 'GEN';
        $prefix = sprintf('ETPB/%s/REQ/%d/', $code, now()->year);

        $seq = DB::table('intake_requests')->where('reference_no', 'like', $prefix . '%')->count() + 1;

        do {
            $candidate = $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $taken = DB::table('intake_requests')->where('reference_no', $candidate)->exists();
            $seq++;
        } while ($taken);

        return $candidate;
    }

    public function scopeVisibleTo($query, User $user)
    {
        if ($user->hasPermission('applications.view_all')) {
            return $query;
        }

        if ($user->hasPermission('applications.view_district')) {
            return $query->where('district_id', $user->district_id);
        }

        return $query->where('user_id', $user->id);
    }

    public function scopeOpen($query)
    {
        return $query->whereIn('status', [self::NEW, self::CONTACTED]);
    }

    /** District Officer (Deputy Administrator) who may call and complete the file. */
    public function canBeHandledBy(User $user): bool
    {
        if (! $user->hasAnyPermission('applications.create', 'applications.update', 'applications.scrutinise')) {
            return false;
        }

        return ($user->hasPermission('applications.view_all')
                && $user->hasAnyPermission('applications.create', 'applications.scrutinise'))
            || ($user->hasPermission('applications.view_district')
                && (int) $user->district_id === (int) $this->district_id);
    }
}
