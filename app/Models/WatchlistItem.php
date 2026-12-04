<?php

namespace App\Models;

use App\Support\ProductName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A vendor (and optionally one of its products) a user runs.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $team_id
 * @property string $vendor
 * @property string|null $product
 * @property string $vendor_key
 * @property string|null $product_key
 * @property list<string>|null $aliases
 * @property list<string>|null $cpes exact NVD products, "vendor:product" in CPE form
 * @property string $alert_level off | any | cve | kev
 */
#[Fillable(['vendor', 'product', 'aliases', 'cpes', 'alert_level'])]
class WatchlistItem extends Model
{
    /** Matches the column default, so fresh models agree with the database. */
    protected $attributes = ['alert_level' => 'off'];

    protected static function booted(): void
    {
        static::saving(function (WatchlistItem $item) {
            $item->vendor_key = ProductName::key($item->vendor);
            $item->product_key = $item->product ? ProductName::key($item->product) : null;
        });
    }

    protected function casts(): array
    {
        return ['aliases' => 'array', 'cpes' => 'array'];
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Entry, $this> */
    public function entries(): BelongsToMany
    {
        return $this->belongsToMany(Entry::class, 'watchlist_hits')->withPivot(['cve_id', 'reason', 'created_at']);
    }

    /** Who gets this item's alerts: the team for team items, otherwise the user. */
    public function owner(): User|Team|null
    {
        return $this->team_id ? $this->team : $this->user;
    }

    public function label(): string
    {
        return $this->product ? "{$this->vendor} {$this->product}" : $this->vendor;
    }

    /**
     * Words that identify this item in story text: the product (or the vendor,
     * when no product is set) plus any aliases.
     *
     * @return list<string>
     */
    public function terms(): array
    {
        return array_values(array_unique(array_filter(array_map('trim', [
            $this->product ?: $this->vendor,
            ...($this->aliases ?? []),
        ]), fn (string $t) => mb_strlen($t) >= 2)));
    }

    /**
     * Products (from NVD / KEV) this item covers.
     *
     * By name: same vendor, and the product name contains the watched product ("NetScaler" covers
     * "NetScaler ADC and NetScaler Gateway").
     * With CPEs picked: exactly those NVD products, plus CISA KEV's names (KEV has no CPEs) matched by name.
     * That keeps look-alikes out ("IOS" no longer covers "IOS XR") and lets renamed products in.
     *
     * @param  Builder<CveProduct>  $query
     * @return Builder<CveProduct>
     */
    public function constrainProducts(Builder $query): Builder
    {
        $cpes = $this->cpeKeys();

        if ($cpes === []) {
            return $this->byName($query);
        }

        return $query->where(function (Builder $q) use ($cpes) {
            foreach ($cpes as [$vendorKey, $productKey]) {
                $q->orWhere(fn (Builder $q) => $q->where('vendor_key', $vendorKey)->where('product_key', $productKey));
            }

            $q->orWhere(fn (Builder $q) => $this->byName($q->where('source', 'kev')));
        });
    }

    /**
     * @param  Builder<CveProduct>  $query
     * @return Builder<CveProduct>
     */
    private function byName(Builder $query): Builder
    {
        $query->where('vendor_key', 'like', '%'.$this->vendor_key.'%');

        if ($this->product_key) {
            $query->where('product_key', 'like', '%'.$this->product_key.'%');
        }

        return $query;
    }

    /**
     * The picked CPEs as comparable keys.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function cpeKeys(): array
    {
        $keys = [];

        foreach ($this->cpes ?? [] as $cpe) {
            [$vendor, $product] = array_pad(explode(':', (string) $cpe, 2), 2, '');
            [$vendorKey, $productKey] = [ProductName::key($vendor), ProductName::key($product)];

            if ($vendorKey !== '' && $productKey !== '') {
                $keys["{$vendorKey}:{$productKey}"] = [$vendorKey, $productKey];
            }
        }

        return array_values($keys);
    }

    /** @return Builder<CveProduct> */
    public function cveProducts(): Builder
    {
        return $this->constrainProducts(CveProduct::query());
    }
}
