<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Eloquent model for customer_label_excel_uploads.
//               One row per uploaded Excel file (batch header).
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerLabelExcelUpload extends Model
{
    protected $table = 'customer_label_excel_uploads';

    protected $fillable = [
        'company_id',
        'production_model_id',
        'model_stage_id',
        'total_rows',
        'excel_original_name',
        'excel_stored_path',
        'excel_file_hash',
        'uploaded_by',
        'uploaded_at',
    ];

    protected $casts = [
        'uploaded_at' => 'datetime',
    ];

    public function serials()
    {
        return $this->hasMany(CustomerLabelExcelSerial::class, 'upload_batch_id');
    }
}
