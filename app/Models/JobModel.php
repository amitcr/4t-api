<?php
namespace App\Models;

class JobModel extends BaseModel
{
    protected $table = 'jobs'; // NO prefix here!
    protected $primaryKey = 'id';
    public $timestamps = false;

    // Allow mass assignment for these fields
    // Mirrors the real table (plugin includes/class-jobs-db.php::create_table()).
    // There is no created_at column; available_at is when the job became runnable.
    protected $fillable = [
        'job_class',
        'payload',
        'status',
        'attempts',
        'available_at',
        'reserved_at',
        'completed_at',
        'failed_at',
    ];
}
