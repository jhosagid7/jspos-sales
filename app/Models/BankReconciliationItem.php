<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BankReconciliationItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'batch_id',
        'line_hash',
        'transaction_date',
        'reference',
        'description',
        'sender_name',
        'amount',
        'status',
        'match_confidence',
        'matched_record_type',
        'matched_record_id',
        'matched_summary',
        'reconciled_by',
        'reconciled_at',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'decimal:2',
        'reconciled_at' => 'datetime',
    ];

    public function batch()
    {
        return $this->belongsTo(BankReconciliationBatch::class, 'batch_id');
    }

    public function reconciledByUser()
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }
}
