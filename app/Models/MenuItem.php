<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\HasTenant;

class MenuItem extends Model
{
    use HasFactory, HasTenant;
    protected $fillable = [
        'restaurant_id',
        'category_id',
        'name',
        'external_sku',
        'description',
        'flavors',
        'image',
        'price',
        'compare_at_price',
        'sort_order',
        'is_available',
        'is_active',
    ];

    protected $appends = ['image'];

    protected function casts(): array
    {
        return [
            'flavors' => 'array',
            'price' => 'decimal:2',
            'compare_at_price' => 'decimal:2',
            'sort_order' => 'integer',
            'is_available' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public const DEFAULT_IMAGE = '/images/tedallal-golden-logo-pure.png';

    /**
     * Normalize raw flavor input (array or comma/newline string) into a clean list or null.
     *
     * @return list<string>|null
     */
    public static function sanitizeFlavors(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $items = is_array($decoded)
                ? $decoded
                : (preg_split('/[,،\r\n]+/u', $raw) ?: []);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return null;
        }

        $clean = [];
        foreach ($items as $entry) {
            if (! is_scalar($entry)) {
                continue;
            }
            $value = trim((string) $entry);
            if ($value !== '' && ! in_array($value, $clean, true)) {
                $clean[] = $value;
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** @return list<string> */
    public function normalizedFlavors(): array
    {
        return self::sanitizeFlavors($this->flavors) ?? [];
    }

    public function hasFlavors(): bool
    {
        return $this->normalizedFlavors() !== [];
    }

    protected function image(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            get: function (?string $value) {
                if (empty($value)) {
                    return self::DEFAULT_IMAGE;
                }

                if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
                    return $value;
                }

                $clean = ltrim(parse_url($value, PHP_URL_PATH) ?? '', '/');
                if (! str_starts_with($clean, 'storage/') && ! str_starts_with($clean, 'images/')) {
                    $clean = 'storage/' . $clean;
                }

                // Check physical file existence in public_path
                $publicFile = public_path($clean);
                if (file_exists($publicFile) && is_file($publicFile)) {
                    if (preg_match('/\.(jpe?g|png)$/i', $clean) === 1) {
                        $webpPath = preg_replace('/\.(jpe?g|png)$/i', '.webp', $clean);
                        if (is_string($webpPath) && is_file(public_path($webpPath))) {
                            return '/' . $webpPath;
                        }
                    }

                    return '/' . $clean;
                }

                // Check in storage/app/public fallback
                if (str_starts_with($clean, 'storage/')) {
                    $storageCandidate = storage_path('app/public/' . substr($clean, 8));
                    if (file_exists($storageCandidate) && is_file($storageCandidate)) {
                        return '/' . $clean;
                    }
                }

                // If file is missing on disk, self-heal to pure golden Tedallal logo
                return self::DEFAULT_IMAGE;
            },
        );
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'category_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function isOrderable(): bool
    {
        return $this->is_active && $this->is_available;
    }

    public function discountPercentage(): ?int
    {
        if ($this->compare_at_price === null) {
            return null;
        }

        $compareAt = (float) $this->compare_at_price;
        $current = (float) $this->price;

        if ($compareAt <= 0 || $compareAt <= $current) {
            return null;
        }

        $pct = (int) round((($compareAt - $current) / $compareAt) * 100);

        return $pct > 0 ? $pct : null;
    }

    public function scopeOrderable($query)
    {
        return $query->where('is_active', true)->where('is_available', true);
    }
}
