<?php

namespace App\Models;

use App\Models\Delivery;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, \Spatie\Permission\Traits\HasRoles, SoftDeletes;

    protected $fillable = [
        'name',
        'address',
        'city',
        'email',
        'password',
        'phone',
        'taxpayer_id',
        'type',
        'seller_id',
        'dispatch_route_id',
        'customer_commission_1_threshold',
        'customer_commission_1_percentage',
        'customer_commission_1_percentage',
        'customer_commission_2_threshold',
        'customer_commission_2_percentage',
        'zone',
        'wallet_balance',
        // Credit configuration fields
        'allow_credit',
        'credit_days',
        'credit_limit',
        'usd_payment_discount',
        'usd_payment_discount_tag',
        'credit_score',
        'credit_status',
        'credit_limit_recommended',
        'last_credit_scoring_at',
        // WhatsApp configuration fields
        'whatsapp_notify_sales',
        'whatsapp_notify_payments',
        'email_notify_sales',
        'email_notify_payments',
        'wa_dispatch_mode',
        'email_dispatch_mode',
        'can_upload_payments',
        'can_place_web_orders',
        'portal_overdue_block_days',
        'allow_overdue_web_orders',
        'allowed_bank_ids',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'password' => 'hashed',
        'allow_credit' => 'boolean',
        'credit_days' => 'integer',
        'credit_limit' => 'decimal:2',
        'usd_payment_discount' => 'decimal:2',
        'whatsapp_notify_sales' => 'boolean',
        'whatsapp_notify_payments' => 'boolean',
        'email_notify_sales' => 'boolean',
        'email_notify_payments' => 'boolean',
        'can_upload_payments' => 'boolean',
        'can_place_web_orders' => 'boolean',
        'portal_overdue_block_days' => 'integer',
        'allow_overdue_web_orders' => 'boolean',
        'allowed_bank_ids' => 'array',
    ];

    public function setNameAttribute($value)
    {
        $this->attributes['name'] = \App\Helpers\NameNormalizer::uppercase($value);
    }

    function sales()
    {
        return $this->hasMany(Sale::class);
    }

    function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function customerConfigs()
    {
        return $this->hasMany(CustomerConfig::class);
    }

    public function latestCustomerConfig()
    {
        return $this->hasOne(CustomerConfig::class)->latestOfMany();
    }

    public function vehicles()
    {
        return $this->hasMany(Vehicle::class);
    }

    public function dispatchRoute()
    {
        return $this->belongsTo(DispatchRoute::class, 'dispatch_route_id');
    }

    /**
     * Scope to search customers with multi-word tokens in any order.
     */
    public function scopeSearch($query, $term)
    {
        if (blank($term)) {
            return $query;
        }

        $term = trim((string)$term);
        $tokens = array_filter(explode(' ', $term));

        return $query->where(function ($q) use ($tokens) {
            foreach ($tokens as $token) {
                $q->where(function ($subQuery) use ($token) {
                    $subQuery->where('name', 'like', "%{$token}%")
                             ->orWhere('taxpayer_id', 'like', "%{$token}%")
                             ->orWhere('phone', 'like', "%{$token}%")
                             ->orWhere('address', 'like', "%{$token}%");
                });
            }
        });
    }

    protected static function booted()
    {
        static::saving(function ($customer) {
            $sellerId = $customer->seller_id;
            $isValidSeller = \App\Models\User::sellers()->where('users.id', $sellerId)->exists();
            
            if (!$isValidSeller) {
                $defaultSeller = \App\Models\User::where('name', 'OFICINA')->first();
                if ($defaultSeller) {
                    $customer->seller_id = $defaultSeller->id;
                }
            }
        });
    }
}
