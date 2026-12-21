<?php

namespace App;

use App\Support\SchemaMemo;
use Illuminate\Database\Eloquent\Model;

class SiteAuditFindingCopy extends Model
{
    protected $table = 'site_audit_finding_copies';

    protected $fillable = [
        'user_id',
        'code',
        'title',
        'help',
        'client_help',
    ];

    protected $casts = [
        'user_id' => 'integer',
    ];

    public static function tableReady(): bool
    {
        return SchemaMemo::hasTable('site_audit_finding_copies');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function hasAnyOverride(): bool
    {
        return trim((string) ($this->title ?? '')) !== ''
            || trim((string) ($this->help ?? '')) !== ''
            || trim((string) ($this->client_help ?? '')) !== '';
    }
}
