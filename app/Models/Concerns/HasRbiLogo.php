<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Storage;

trait HasRbiLogo
{
    public function logoDataUri(): ?string
    {
        if (! $this->logo_path || ! Storage::exists($this->logo_path)) {
            return null;
        }

        return 'data:'.Storage::mimeType($this->logo_path).';base64,'.base64_encode(Storage::get($this->logo_path));
    }
}
