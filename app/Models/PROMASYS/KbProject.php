<?php

namespace App\Models\PROMASYS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KbProject extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'sqlsrv_kanban';
    protected $table = 'kb_project_mstr';

    protected $fillable = [
        'kbp_code',
        'kbp_name',
        'kbp_desc',
        'kbp_mode',
        'kbp_owner',
        'kbp_visibility',
        'kbp_is_active',
        'kbp_settings',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'kbp_is_active' => 'boolean',
        'kbp_settings' => 'array',
    ];

    public function members()
    {
        return $this->hasMany(KbMember::class, 'kbp_id');
    }

    public function stages()
    {
        return $this->hasMany(KbStage::class, 'kbp_id');
    }

    public function cards()
    {
        return $this->hasMany(KbCard::class, 'kbp_id');
    }

    public function labels()
    {
        return $this->hasMany(KbLabel::class, 'kbp_id');
    }

    public function sprints()
    {
        return $this->hasMany(KbSprint::class, 'kbp_id');
    }

    public function activities()
    {
        return $this->hasMany(KbActivity::class, 'kbp_id');
    }

    public function cardSeq()
    {
        return $this->hasOne(KbCardSeq::class, 'kbp_id');
    }
}
