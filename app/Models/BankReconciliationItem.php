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
        'matched_record_ids',
        'matched_summary',
        'reconciled_by',
        'reconciled_at',
    ];

    protected $casts = [
        'transaction_date' => 'date',
        'amount' => 'decimal:2',
        'matched_record_ids' => 'array',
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

    /**
     * Devuelve todos los IDs de registros POS vinculados a esta línea (soporta 1-a-1 y 1-a-N).
     */
    public function getAllMatchedIds(): array
    {
        $ids = [];
        if (is_array($this->matched_record_ids)) {
            foreach ($this->matched_record_ids as $id) {
                if ($id) {
                    $ids[] = (int) $id;
                }
            }
        }
        if ($this->matched_record_id) {
            $ids[] = (int) $this->matched_record_id;
        }

        return array_values(array_unique($ids));
    }
}
