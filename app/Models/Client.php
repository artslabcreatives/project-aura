<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_name',
        'tax_number',
        'industry',
        'website',
        'phone',
        'email',
        'address',
        'notes',
        'created_by',
        'xero_contact_id',
    ];

    /**
     * Strip any trailing "-7000" (or "- 7000") suffix from a TIN / tax number.
     */
    public static function normalizeTaxNumber(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $cleaned = preg_replace('/\s*-\s*7000\s*$/', '', trim($value));
        $cleaned = trim((string) $cleaned);

        return $cleaned === '' ? null : $cleaned;
    }

    /**
     * Always normalize tax_number when reading or writing.
     */
    protected function taxNumber(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => self::normalizeTaxNumber($value),
            set: fn (?string $value) => self::normalizeTaxNumber($value),
        );
    }

    /**
     * Get the contacts for the client.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    /**
     * Get the user who created the client.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the projects for the client.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Get the estimates for the client.
     */
    public function estimates(): HasMany
    {
        return $this->hasMany(Estimate::class);
    }

    /**
     * Get the invoices for the client.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
