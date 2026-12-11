<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BankReconciliationBatch extends Model
{
    use HasFactory;

    protected $fillable = [
        'account_type',
        'bank_id',
        'account_label',
        'currency_code',
        'parser_used',
        'file_name',
        'period_start',
        'period_end',
        'total_pdf_credits',
        'total_reconciled',
        'total_pending_pos',
        'credits_count',
        'reconciled_count',
        'suggested_count',
        'unmatched_count',
        'user_id',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'total_pdf_credits' => 'decimal:2',
        'total_reconciled' => 'decimal:2',
        'total_pending_pos' => 'decimal:2',
        'credits_count' => 'integer',
        'reconciled_count' => 'integer',
        'suggested_count' => 'integer',
        'unmatched_count' => 'integer',
    ];

    public function bank()
    {
        return $this->belongsTo(Bank::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(BankReconciliationItem::class, 'batch_id');
    }

    public function recalculateTotals(): void
    {
        $items = $this->items()->get();
        $activeItems = $items->where('status', '!=', 'ignored');
        $reconciled = $items->where('status', 'reconciled');
        $suggested = $items->where('status', 'suggested');
        $unmatched = $items->where('status', 'unmatched');

        $this->update([
            'credits_count' => $activeItems->count(),
            'total_pdf_credits' => round((float) $activeItems->sum('amount'), 2),
            'reconciled_count' => $reconciled->count(),
            'total_reconciled' => round((float) $reconciled->sum('amount'), 2),
            'suggested_count' => $suggested->count(),
            'unmatched_count' => $unmatched->count(),
            'total_pending_pos' => round((float) ($suggested->sum('amount') + $unmatched->sum('amount')), 2),
        ]);
    }
}
