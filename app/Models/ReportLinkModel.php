<?php
namespace App\Models;

/**
 * Eloquent model for the mytemp_report_links table (created by Plugin 1).
 *
 * One row per emailed report download link. Only the SHA-256 hash of the token is stored.
 */
class ReportLinkModel extends BaseModel
{
    protected $table = 'mytemp_report_links'; // NO prefix here!
    protected $primaryKey = 'link_id';
    public $timestamps = false;

    protected $fillable = [
        'token_hash',
        'assessment_id',
        'report_type',
        'recipient_email',
        'recipient_user_id',
        'recipient_role',
        'source',
        'expires_at',
        'last_used_at',
        'use_count',
        'replaced_by',
        'renewed_at',
        'created_at',
    ];
}
