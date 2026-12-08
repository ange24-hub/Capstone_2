<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PopulationReportTemplate extends Model
{
    public $timestamps = false;
    protected $casts = ['mapping' => 'array'];
    protected $hidden = ['workbook'];

    public static function latestFor(string $section): ?self
    {
        return static::where('section', $section)->orderByDesc('revision')->first(['id', 'revision', 'name']);
    }

    public static function publish(string $section, int $previous, ?string $name, ?string $bytes, ?array $mapping): void
    {
        if ((int) static::latestFor($section)?->revision !== $previous || ! static::query()->insertOrIgnore([
            'section' => $section, 'revision' => $previous + 1, 'name' => $name,
            'workbook' => $bytes === null ? null : base64_encode($bytes),
            'mapping' => $mapping === null ? null : json_encode($mapping, JSON_THROW_ON_ERROR),
        ])) {
            throw ValidationException::withMessages(['version' => 'Another administrator changed this template. Reopen settings to use the latest revision.']);
        }
    }
}
