<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistryReportSubmission extends Model
{
    public const COLUMNS = [
        'household_number' => 'HH No.', 'family_number' => 'Family No.', 'last_name' => 'Last Name',
        'first_name' => 'First Name', 'middle_name' => 'Middle Name', 'suffix' => 'Qualifier',
        'relationship_to_head' => 'Relationship to Household Head', 'purok' => 'Purok / Sitio',
        'birth_place' => 'Place of Birth', 'birth_date' => 'Birth (mm-dd-yy)', 'recorded_age' => 'Age',
        'sex' => 'Sex (M/F)', 'civil_status' => 'Civil Status', 'education_level' => 'Grade/Year/Level Completed',
        'religion' => 'Religion', 'occupation' => 'Occupation', 'remarks' => 'Other Info', 'ethnicity' => 'Ethnicity',
        'residence_status' => 'Residence status',
    ];

    public static function displayRow(array $row): array
    {
        if (!empty($row['birth_date'])) {
            $row['birth_date'] = \Carbon\Carbon::parse($row['birth_date'])->format('m-d-y');
        }
        $row['sex'] = ['Male' => 'M', 'Female' => 'F'][$row['sex'] ?? ''] ?? ($row['sex'] ?? '');
        return array_map(fn ($key) => $row[$key] ?? '', array_keys(self::COLUMNS));
    }

    protected $fillable = [
        'barangay_id', 'submitted_by', 'scope', 'barangay_name', 'as_of',
        'record_count', 'snapshot', 'snapshot_hash', 'submitted_at',
    ];

    protected $casts = [
        'as_of' => 'datetime',
        'submitted_at' => 'datetime',
        'snapshot' => 'array',
    ];

    public static function scopes(): array
    {
        return [
            'registered' => 'Consolidated / All Registered',
            Inhabitant::RESIDENCE_HERE => 'Living in Barangay',
            Inhabitant::RESIDENCE_ELSEWHERE => 'Registered, Living Elsewhere',
            Inhabitant::RESIDENCE_UNCONFIRMED => 'Residence Needs Confirmation',
        ];
    }

    public function scopeLabel(): string
    {
        return self::scopes()[$this->scope] ?? 'Registry Records';
    }

    public function reference(): string
    {
        return 'REG-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
