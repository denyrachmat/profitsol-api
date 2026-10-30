<?php

namespace App\Models\DMS;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DMSDocVersion extends Model
{
    use HasFactory;

    protected $connection = 'sqlsrv_dms';
    protected $table = 'dms_doc_version';

    protected $fillable = [
        'ddm_id',
        'ddmv_no',
        'ddmv_doc_name',
        'ddmv_doc_real_name',
        'ddmv_doc_size',
        'ddmv_note',
        'p_u_username',
    ];

    public function document()
    {
        return $this->belongsTo(DMSDocMstr::class, 'ddm_id', 'id');
    }
}
