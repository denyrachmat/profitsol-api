<?php

namespace App\Models\AMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ApprovalMaster extends Model
{
    use HasFactory;
    protected $connection = 'sqlsrv_ams';
    protected $table = 'ams_apprv_mstr';

    protected $fillable = [
        'p_u_username',
        'ams_idapv',
        'ams_title',
        'ams_content',
        'ams_source',
        'ams_source_config',
        'ams_content_variables',
    ];

    protected $casts = [
        'ams_source_config' => 'array',
        'ams_content_variables' => 'array',
    ];

    public function det() {
        return $this->hasMany(ApprovalMapDetail::class, 'amsm_id', 'id');
    }

    public function apprvSet() {
        return $this->hasOne(ApprovalSetDetail::class, 'amsm_id', 'id');
    }
}
