<?php

namespace App\Models;

use App\Support\HouseholdRbi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class RbiFormVersion extends Model
{
    public $incrementing = false;

    protected $casts = ['id' => 'integer', 'labels' => 'array', 'extra_columns' => 'array'];

    public static function current(): self
    {
        return static::orderByDesc('id')->first() ?? new self;
    }

    public function memberFields(): array
    {
        $standard = array_replace(HouseholdRbi::fields(), $this->labels ?? []);

        return $standard + array_column($this->extra_columns ?? [], 'label', 'key');
    }

    public function workbookTemplate(): BelongsTo
    {
        return $this->belongsTo(RbiWorkbookTemplate::class, 'workbook_template_id')->select(['id', 'name', 'mapping']);
    }

    public function entryFields(): array
    {
        $fields = $this->memberFields();
        $mapping = $this->workbookTemplate?->mapping;
        if (! $mapping) {
            return $fields;
        }
        $positions = $mapping['cells'];
        // JSON object key order varies by database. Use worksheet coordinates for the entry form.
        uasort($positions, static function (string $a, string $b): int {
            preg_match('/^([A-Z]+)(\d+)$/', $a, $left);
            preg_match('/^([A-Z]+)(\d+)$/', $b, $right);
            return [(int) $left[2], strlen($left[1]), $left[1]] <=> [(int) $right[2], strlen($right[1]), $right[1]];
        });
        $ordered = [];
        foreach ($positions as $key => $ref) {
            if (str_starts_with($key, 'member_') && isset($fields[$field = substr($key, 7)])) {
                $ordered[$field] = $mapping['headings'][$ref] ?? $fields[$field];
            }
        }
        return $ordered + $fields;
    }

    public function publishRevision(array $labels, array $extra, ?int $workbookId): void
    {
        $inserted = static::query()->insertOrIgnore([
            'id' => (int) $this->id + 1,
            'labels' => json_encode($labels, JSON_THROW_ON_ERROR),
            'extra_columns' => json_encode(array_values($extra), JSON_THROW_ON_ERROR),
            'workbook_template_id' => $workbookId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! $inserted) {
            throw ValidationException::withMessages(['version' => 'The form was updated by another administrator. Review the latest version and try again.']);
        }
    }

    public function columnWidths(): array
    {
        return array_merge(HouseholdRbi::widths(), array_fill(0, count($this->extra_columns ?? []), 8));
    }

    public function rowRules(): array
    {
        $rules = [];
        foreach ($this->extra_columns ?? [] as $column) {
            $rules['rows.*.'.$column['key']] = match ($column['type']) {
                'number' => ['nullable', 'numeric'],
                'date' => ['nullable', 'date_format:Y-m-d'],
                'text' => ['nullable', 'string', 'max:255'],
            };
        }

        return $rules;
    }
}
