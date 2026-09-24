<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

use App\Core\JsonToObjectCast;
use Carbon\Carbon;
use App\Core\Config;
use Illuminate\Database\Capsule\Manager as DB;

class AssessmentModel extends BaseModel
{
    protected $table = 'mytemp_assessments'; // NO prefix here!
    protected $primaryKey = 'assessment_id';
    public $timestamps = false;

    protected $fillable = [
        'assessment_id',
        'user_id',
        'participant_id',
        'first_name',
        'last_name',
        'session_id',
        'application_id',
        'survey_id',
        'needs_survey_id',
        'assessment_result_id',
        'assessment_status',
        'needs_assessment_status',
        'pdf_status',
        'override_notes',
        'created_at',
        'started_at',
        'completed_at',
        'modified_at',
        'manual_request',
        'upgraded_at',
        'access_level',
        'questionsCompleted',
        'details',
        'pdf_script',
    ];

    protected $casts = [
        'details' => JsonToObjectCast::class,
        'modified_at' => 'datetime',
    ];

    public function payment(): HasOne
    {
        return $this->hasOne(AssessmentPaymentModel::class, 'assessment_id', 'assessment_id');
    }
    
    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id', 'ID');
    }
    
    public function participant(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'participant_id', 'participant_id');
    }

    public function couponTracks()
    {
        return $this->hasMany(CouponTrackingModel::class, 'assessment_id', 'assessment_id');
    }

    /**
     * Scope for abandoned assessments
     */
    public function scopeAbandoned($query)
    {
        // Default window: 70 → 60 minutes ago
        $start = Carbon::now()->subMinutes(70);
        $end   = Carbon::now()->subMinutes(60);

        // Override for staging/local environments
        if (in_array(Config::get('app.env'), ["staging", "local"])) {
            $start = Carbon::now()->subDays(365);
            $end   = Carbon::now()->subMinute();
        }
        
        return $query->where('needs_assessment_status', 'completed')
            ->where('assessment_status', 'completed')
            ->whereBetween('modified_at', [$start, $end])
            // Not already in the subscription ledger. Replaces the old JSON
            // predicate on details->subscribed_at, which could not be indexed.
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('mytemp_mailjet_subscriptions')
                    ->whereColumn(
                        'mytemp_mailjet_subscriptions.assessment_id',
                        'mytemp_assessments.assessment_id'
                    )
                    ->where('mytemp_mailjet_subscriptions.campaign_key', 'abandoned');
            })
            // Legacy guard, kept until the backfill has run everywhere: rows
            // subscribed before the ledger existed still carry this key, and on
            // local/staging the window widens to 365 days, which would otherwise
            // sweep them all back up and re-subscribe them.
            ->whereNull(DB::raw("JSON_UNQUOTE(JSON_EXTRACT(details, '$.subscribed_at'))"))
            ->orderBy('modified_at', 'ASC');
    }
}
