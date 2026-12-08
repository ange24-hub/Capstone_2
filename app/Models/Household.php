<?php

namespace App\Models;

use App\Support\PopulationMarkers;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Household extends Model
{
    use HasFactory;

    protected $fillable = [
        'barangay_id',
        'household_number',
        'household_name',
        'purok',
        'address',
        'latitude',
        'longitude',
        'offline_uuid',
        'gps_accuracy',
        'location_captured_at',
    ];

    protected $casts = [
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'gps_accuracy' => 'decimal:2',
        'location_captured_at' => 'datetime',
    ];

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function inhabitants(): HasMany
    {
        return $this->hasMany(Inhabitant::class);
    }

    public function coordinate(): string
    {
        if ($this->latitude === null || $this->longitude === null) {
            return 'Not set';
        }

        return $this->latitude . ', ' . $this->longitude;
    }

    public function scopeWithRegistryName(Builder $query): Builder
    {
        // Prefer an explicitly recorded household head. For older records, use the first named member.
        $representative = Inhabitant::select('id')->whereColumn('household_id', 'households.id')
            ->whereRaw("COALESCE(NULLIF(TRIM(first_name), ''), NULLIF(TRIM(last_name), '')) IS NOT NULL")
            ->orderByRaw("CASE LOWER(TRIM(relationship_to_head))
                WHEN 'household head' THEN 0 WHEN 'head of household' THEN 0
                WHEN 'head' THEN 1 WHEN 'self' THEN 1 ELSE 2 END")->orderBy('id')->limit(1);

        return $query->addSelect(['registry_representative_id' => $representative])
            ->with('registryRepresentative:id,first_name,middle_name,last_name,suffix,relationship_to_head');
    }

    public function registryRepresentative(): BelongsTo
    {
        return $this->belongsTo(Inhabitant::class, 'registry_representative_id');
    }

    public function pinCategory(string $seniorCutoff): string
    {
        $senior = false;
        $pwd = false;
        foreach ($this->seniorAndPwdMembers($seniorCutoff) as [, $isSenior, $isPwd]) {
            $senior = $senior || $isSenior;
            $pwd = $pwd || $isPwd;
            if ($senior && $pwd) {
                return 'senior_pwd';
            }
        }
        return $senior ? 'senior' : ($pwd ? 'pwd' : 'household');
    }

    public function seniorAndPwdMembers(string $seniorCutoff): \Generator
    {
        foreach ($this->inhabitants as $resident) {
            if ($resident->status !== Inhabitant::STATUS_ACTIVE || $resident->residence_status === Inhabitant::RESIDENCE_ELSEWHERE
                || $resident->barangay_id !== $this->barangay_id) {
                continue;
            }
            $birth = substr((string) $resident->getRawOriginal('birth_date'), 0, 10);
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $birth);
            $senior = ($date && $date->format('Y-m-d') === $birth && $birth <= $seniorCutoff)
                || PopulationMarkers::has($resident->remarks, 'sc');
            $pwd = PopulationMarkers::has($resident->remarks, 'pwd');
            if ($senior || $pwd) {
                yield [$resident, $senior, $pwd];
            }
        }
    }

    public function registryMapName(): string
    {
        if (filled($this->household_name)) {
            return $this->household_name;
        }
        $person = $this->registryRepresentative;
        if (! $person) {
            return 'Household '.$this->household_number.' (name not recorded)';
        }
        $isHead = in_array(strtolower(trim((string) $person->relationship_to_head)), ['household head', 'head of household', 'head', 'self'], true);

        return ($isHead ? 'Household head: ' : 'RBI member: ').$person->fullName();
    }
}
