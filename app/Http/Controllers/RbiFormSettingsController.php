<?php

namespace App\Http\Controllers;

use App\Models\RbiFormVersion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RbiFormSettingsController extends Controller
{
    public function index(): View
    {
        return view('municipal.rbi-form-settings', ['version' => RbiFormVersion::current()]);
    }

    public function publish(Request $request): RedirectResponse
    {
        $version = RbiFormVersion::current();
        $fields = $version->memberFields();
        $extra = array_column($version->extra_columns ?? [], null, 'key');
        $labels = $version->labels ?? [];
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'action' => ['required', Rule::in(['add', 'rename', 'remove'])],
            'key' => ['required_unless:action,add', 'nullable', Rule::in(array_keys($fields))],
            'label' => ['required_unless:action,remove', 'nullable', 'string', 'max:80'],
            'type' => ['required_if:action,add', 'nullable', Rule::in(['text', 'number', 'date'])],
        ]);
        $id = (int) $version->id;
        $stale = 'The form was updated by another administrator. Review the latest columns and try again.';
        if ((int) $data['version'] !== $id) {
            throw ValidationException::withMessages(['version' => $stale]);
        }
        $key = $data['key'] ?? null;
        if ($data['action'] === 'remove') {
            if (! isset($extra[$key])) {
                throw ValidationException::withMessages(['key' => 'Only additional columns can be removed.']);
            }
            unset($extra[$key]);
        } else {
            $label = $data['label'];
            foreach ($fields as $field => $existing) {
                if (($data['action'] === 'add' || $field !== $key) && mb_strtolower($existing) === mb_strtolower($label)) {
                    throw ValidationException::withMessages(['label' => 'Choose a different column name.']);
                }
            }
            if ($data['action'] === 'add') {
                $key = 'custom_'.Str::uuid();
                $extra[$key] = ['key' => $key, 'label' => $label, 'type' => $data['type']];
            } elseif (isset($extra[$key])) {
                $extra[$key]['label'] = $label;
            } else {
                $labels[$key] = $label;
            }
        }

        if ($data['action'] === 'remove' && isset($version->workbookTemplate?->mapping['cells']['member_'.$key])) {
            throw ValidationException::withMessages(['key' => 'This column is used by the active Excel template. Replace that template or switch to the built-in layout first.']);
        }
        $version->publishRevision($labels, $extra, $version->workbook_template_id);

        return redirect()->route('municipal.rbi-form.index')->with('status', 'Form updated for new monthly reports.');
    }
}
