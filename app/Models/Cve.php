<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $cve_id
 * @property float|null $cvss_score
 * @property string|null $severity
 * @property string|null $cvss_vector
 * @property string|null $description
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $nvd_checked_at
 * @property bool $in_kev
 * @property string|null $kev_vendor
 * @property string|null $kev_product
 * @property string|null $kev_name
 * @property CarbonImmutable|null $kev_added_on
 * @property CarbonImmutable|null $kev_due_on
 * @property bool $kev_ransomware
 * @property float|null $epss_score
 * @property float|null $epss_percentile
 * @property CarbonImmutable|null $epss_date
 * @property CarbonImmutable|null $epss_checked_at
 * @property CarbonImmutable|null $scored_at
 */
#[Fillable([
    'cve_id', 'cvss_score', 'severity', 'cvss_vector', 'description', 'published_at', 'nvd_checked_at',
    'in_kev', 'kev_vendor', 'kev_product', 'kev_name', 'kev_added_on', 'kev_due_on', 'kev_ransomware',
    'epss_score', 'epss_percentile', 'epss_date', 'epss_checked_at', 'scored_at',
])]
class Cve extends Model
{
    protected function casts(): array
    {
        return [
            'cvss_score' => 'float',
            'published_at' => 'datetime',
            'nvd_checked_at' => 'datetime',
            'in_kev' => 'boolean',
            'kev_added_on' => 'date',
            'kev_due_on' => 'date',
            'kev_ransomware' => 'boolean',
            'epss_score' => 'float',
            'epss_percentile' => 'float',
            'epss_date' => 'date',
            'epss_checked_at' => 'datetime',
            'scored_at' => 'datetime',
        ];
    }

    /** @return BelongsToMany<Entry, $this> */
    public function entries(): BelongsToMany
    {
        return $this->belongsToMany(Entry::class);
    }

    /** @return HasMany<CveProduct, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(CveProduct::class)->orderBy('vendor')->orderBy('product');
    }

    /** Severity bucket from the CVSS score (NVD's v3 ranges). */
    public static function severityFor(?float $score): ?string
    {
        return match (true) {
            $score === null => null,
            $score >= 9.0 => 'critical',
            $score >= 7.0 => 'high',
            $score >= 4.0 => 'medium',
            $score > 0.0 => 'low',
            default => 'none',
        };
    }

    /** Flux badge color for the severity. */
    public function color(): string
    {
        return match ($this->severity) {
            'critical' => 'red',
            'high' => 'orange',
            'medium' => 'amber',
            'low' => 'lime',
            default => 'zinc',
        };
    }

    /** EPSS at or above this (10%) counts as "likely to be exploited". */
    public const EPSS_LIKELY = 0.1;

    /** "12.3%", "0.4%", "<0.1%": the EPSS chance as a percentage. */
    public static function formatEpss(?float $score): ?string
    {
        return match (true) {
            $score === null => null,
            $score < 0.001 => '<0.1%',
            // Never "100%": EPSS is a likelihood, not a certainty.
            $score >= 0.9995 => '>99.9%',
            default => rtrim(rtrim(number_format($score * 100, 1), '0'), '.').'%',
        };
    }

    public function epssLabel(): ?string
    {
        return self::formatEpss($this->epss_score);
    }

    public function epssLikely(): bool
    {
        return $this->epss_score !== null && $this->epss_score >= self::EPSS_LIKELY;
    }

    /** Flux badge color for the EPSS score: stronger as exploitation gets likelier. */
    public function epssColor(): string
    {
        return match (true) {
            $this->epss_score === null => 'zinc',
            $this->epss_score >= 0.5 => 'red',
            $this->epss_score >= self::EPSS_LIKELY => 'amber',
            default => 'zinc',
        };
    }

    public function nvdUrl(): string
    {
        return 'https://nvd.nist.gov/vuln/detail/'.$this->cve_id;
    }
}
