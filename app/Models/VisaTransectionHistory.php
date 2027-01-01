<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use App\Models\Resort;
use App\Models\VisaWallets;

class VisaTransectionHistory extends Model
{
    use HasFactory;

    public $table = 'visa_transection_histories';
    protected $fillable = [
        'resort_id',
        'to_wallet',
        'from_wallet',
        'Amt',
        'to_wallet_realAmt',
        'from_wallet_realAmt',
        'Payment_Date',
        'file',
        'comments',
        'ToEmployee',
        'Employee_id',
        'entry_type',
        'old_amount',
        'new_amount',
        'created_by',
    ];
    protected $casts = [
        'Payment_Date' => 'date',
        'Amt' => 'decimal:2',
        'to_wallet_realAmt' => 'decimal:2',
        'from_wallet_realAmt' => 'decimal:2',
        'old_amount' => 'decimal:2',
        'new_amount' => 'decimal:2',
    ];

    /**
     * Log a hand-typed wallet balance (rule 2, audit H9): old and new balance, the
     * difference, the reason and who did it. A rise is shown as money into the
     * wallet, a fall as money out of it.
     */
    public static function logAdjustment(VisaWallets $wallet, float $old, float $new, string $reason, $user): self
    {
        $diff = round($new - $old, 2);
        $by = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->email ?? 'User');
        return self::create([
            'resort_id'           => $wallet->resort_id,
            'to_wallet'           => $diff >= 0 ? $wallet->id : null,
            'from_wallet'         => $diff < 0 ? $wallet->id : null,
            'Amt'                 => abs($diff),
            'to_wallet_realAmt'   => $diff >= 0 ? $new : 0,
            'from_wallet_realAmt' => $diff < 0 ? $new : 0,
            'Payment_Date'        => now(),
            'comments'            => 'Balance set by hand by ' . $by . ' from ' . number_format($old, 2) . ' to ' . number_format($new, 2) . '. Reason: ' . $reason,
            'entry_type'          => 'adjustment',
            'old_amount'          => $old,
            'new_amount'          => $new,
            'created_by'          => $user->id ?? null,
        ]);
    }
    public function toWallet()
    {
        return $this->belongsTo(VisaWallets::class, 'to_wallet');
    }
    public function fromWallet()
    {
        return $this->belongsTo(VisaWallets::class, 'from_wallet');
    }
    public function toWalletChildren()
    {
        return $this->hasMany(VisaWallets::class, 'to_wallet');
    }
    public function fromWalletChildren()
    {
        return $this->hasMany(VisaWallets::class, 'from_wallet');
    }
    public function resort()
    {
        return $this->belongsTo(Resort::class);
    }
    public static function boot()
    {
        parent::boot();
        static::creating(function ($model) 
        {
            // The column is resort_name (->name was always null, so every id was
            // XXX-...). A random suffix keeps two rows written in the same second
            // (a two-employee refund, two organizations) from hitting the unique key.
            $resort = Resort::find($model->resort_id);
            if ($resort && trim((string) $resort->resort_prefix) !== '') {
                $initials = strtoupper(trim($resort->resort_prefix));
            } elseif ($resort && trim((string) $resort->resort_name) !== '') {
                $initials = collect(preg_split('/\s+/', trim($resort->resort_name)))->map(fn ($word) => strtoupper(substr($word, 0, 1)))->implode('');
            } else {
                $initials = 'XXX';
            }

            $model->transaction_id = $initials . '-' . now()->format('YmdHis') . '-' . strtoupper(Str::random(5));
        });
    }
}
