<?php

// ============================================================
// Author : Kiran-Designx
// Date : 2026-07-01
// Description : Eloquent model for customer_label_excel_serials.
//               Each row is one serial number from an uploaded
//               Excel file. Consumed once during MQTT print.
// ============================================================

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerLabelExcelSerial extends Model
{
    protected $table = 'customer_label_excel_serials';

    protected $fillable = [
        'company_id',
        'production_model_id',
        'model_stage_id',
        'upload_batch_id',
        'sno',
        'serial_no',
        'm_lot_number',
        'sequence_serial_number',
        'is_consumed',
        'consumed_customer_label_id',
        'consumed_at',
    ];

    protected $casts = [
        'is_consumed' => 'boolean',
        'consumed_at' => 'datetime',
    ];

    public function uploadBatch()
    {
        return $this->belongsTo(CustomerLabelExcelUpload::class, 'upload_batch_id');
    }

    // [Kiran-Designx | 2026-07-02] Links back to the customer_labels row created when this serial was consumed at print time
    public function consumedCustomerLabel()
    {
        return $this->belongsTo(CustomerLabel::class, 'consumed_customer_label_id');
    }
}
