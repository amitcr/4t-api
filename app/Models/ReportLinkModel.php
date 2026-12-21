<?php
namespace App\Models;

/**
 * Eloquent model for the mytemp_assessment_links table (created by Plugin 1).
 *
 * One row per emailed report download link. Only the SHA-256 hash of the token is stored.
 */
class ReportLinkModel extends BaseModel
{
    protected $table = 'mytemp_assessment_links'; // NO prefix here!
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
        'last_used_at',
        'use_count',
        'created_at',
    ];
}
