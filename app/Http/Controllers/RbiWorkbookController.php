<?php

namespace App\Http\Controllers;

use App\Models\RbiFormVersion;
use App\Models\RbiWorkbookTemplate;
use App\Services\RbiTemplateWorkbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RbiWorkbookController extends Controller
{
    public function edit(Request $request)
    {
        $version = RbiFormVersion::current();
        $token = $request->query('from');
        $draft = is_string($token) && Str::isUuid($token) ? $this->draft($request, $token) : null;
        $demo = $draft['demo'] ?? $request->boolean('demo');
        return view('municipal.rbi-template-edit', ['version' => $version, 'demo' => $demo,
            'fields' => RbiTemplateWorkbook::fields($version), 'draftToken' => $draft ? $token : null, 'issues' => $draft['issues'] ?? [],
            'name' => $draft['name'] ?? ($demo ? 'Defense sample – household record' : ''),
            'mapping' => $draft['mapping'] ?? ($demo ? RbiTemplateWorkbook::demoMapping() : ['members' => 1, 'deaths' => 1, 'cells' => []])]);
    }

    public function sample()
    {
        return response()->download(resource_path('rbi/defense-sample.xlsx'), 'RBI-defense-sample.xlsx');
    }

    public function upload(Request $request, RbiTemplateWorkbook $service)
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'workbook' => ['required', 'file', 'extensions:xlsx', 'max:2048']]);
        $version = RbiFormVersion::current();
        $this->checkVersion($version, (int) $data['version']);
        $file = $request->file('workbook');
        $bytes = $file->get();
        $detected = $service->detectMapping($file->getRealPath(), $version);
        $draft = $detected + ['name' => Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 120, '') ?: 'RBI form',
            'version' => (int) $version->id, 'workbook' => base64_encode($bytes), 'demo' => false];
        if (! $draft['issues'] && ! $draft['unmatched']) {
            try {
                $service->fill($bytes, $service->entries($draft['mapping'], $service::sampleData($version)));
            } catch (ValidationException $error) {
                $draft['issues'][] = $error->getMessage();
            }
        }
        if (! $draft['issues'] && ! $draft['unmatched']) {
            return $this->publish($draft);
        }
        $token = $this->saveDraft($request, $draft);
        return $draft['issues']
            ? redirect()->route('municipal.rbi-template.edit', ['from' => $token])
            : redirect()->route('municipal.rbi-template.match', $token);
    }

    public function matchFields(Request $request, string $token, RbiTemplateWorkbook $service)
    {
        $draft = $this->draft($request, $token);
        abort_unless(! empty($draft['unmatched']) && empty($draft['issues']), 404);
        $version = RbiFormVersion::current();
        $this->checkVersion($version, $draft['version']);
        $available = array_diff_key($service::fields($version), $draft['mapping']['cells']);
        $options = [];
        foreach ($draft['unmatched'] as $ref => $field) {
            $options[$ref] = array_filter($available, function ($key) use ($field) {
                $group = str_starts_with($key, 'member_') ? 'member' : (str_starts_with($key, 'death_') ? 'death' : 'report');
                return $group === $field['group'];
            }, ARRAY_FILTER_USE_KEY);
        }
        if ($request->isMethod('get')) {
            return view('municipal.rbi-template-match', compact('draft', 'token', 'options'));
        }
        $rules = [];
        foreach ($options as $ref => $choices) {
            $rules['answers.'.$ref] = ['required', 'string', \Illuminate\Validation\Rule::in([...array_keys($choices), 'skip'])];
        }
        $answers = $request->validate($rules)['answers'];
        foreach ($answers as $ref => $key) {
            if ($key === 'skip') {
                continue;
            }
            if (isset($draft['mapping']['cells'][$key])) {
                throw ValidationException::withMessages(['answers' => 'Choose each RBI field only once.']);
            }
            $draft['mapping']['cells'][$key] = $ref;
            $draft['mapping']['headings'][$ref] = $draft['unmatched'][$ref]['label'];
        }
        $service->fill(base64_decode($draft['workbook']), $service->entries($draft['mapping'], $service::sampleData($version)));
        $response = $this->publish($draft);
        Cache::forget($this->draftKey($request, $token));
        return $response;
    }

    public function preview(Request $request, RbiTemplateWorkbook $service)
    {
        $version = RbiFormVersion::current();
        $fields = $service::fields($version);
        $token = $request->input('from');
        $draft = is_string($token) && Str::isUuid($token) ? $this->draft($request, $token) : null;
        $demo = $draft['demo'] ?? $request->boolean('demo');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'version' => ['required', 'integer'],
            'workbook' => [$demo || $draft ? 'nullable' : 'required', 'file', 'extensions:xlsx', 'max:2048'],
            'members' => ['required', 'integer', 'between:1,100'],
            'deaths' => ['required', 'integer', 'between:1,100'],
            'cells' => ['required', 'array:'.implode(',', array_keys($fields))],
            'cells.*' => ['nullable', 'string', 'max:10'],
        ]);
        $this->checkVersion($version, (int) $data['version']);
        $cells = array_map('strtoupper', array_filter($data['cells'], 'filled'));
        if (! collect(array_keys($cells))->contains(fn ($key) => str_starts_with($key, 'member_'))) {
            throw ValidationException::withMessages(['cells' => 'Choose at least one resident field to place in the form.']);
        }
        $bytes = $draft ? base64_decode($draft['workbook']) : ($demo
            ? file_get_contents(resource_path('rbi/defense-sample.xlsx')) : $request->file('workbook')->get());
        $mapping = ['members' => (int) $data['members'], 'deaths' => (int) $data['deaths'], 'cells' => $cells];
        $entries = $service->entries($mapping, $service::sampleData($version));
        $service->fill($bytes, $entries);
        $draft = ['name' => $data['name'], 'version' => (int) $version->id, 'mapping' => $mapping,
            'workbook' => base64_encode($bytes), 'demo' => $demo];
        $token = $this->saveDraft($request, $draft);
        return redirect()->route('municipal.rbi-template.review', $token);
    }

    public function review(Request $request, string $token, RbiTemplateWorkbook $service)
    {
        $draft = $this->draft($request, $token);
        $version = RbiFormVersion::find($draft['version']) ?? new RbiFormVersion;
        $entries = $service->entries($draft['mapping'], $service::sampleData($version));
        if ($request->boolean('download')) {
            return response($service->fill(base64_decode($draft['workbook']), $entries), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="RBI-preview-fictional-data.xlsx"', 'Cache-Control' => 'no-store']);
        }
        return view('municipal.rbi-template-review', ['draft' => $draft, 'token' => $token, 'entries' => $entries,
            'fields' => $service::fields($version)]);
    }

    public function activate(Request $request, string $token)
    {
        $draft = $this->draft($request, $token);
        abort_if(! empty($draft['issues']) || ! empty($draft['unmatched']), 422);
        $response = $this->publish($draft);
        Cache::forget($this->draftKey($request, $token));
        return $response;
    }

    private function publish(array $draft)
    {
        DB::transaction(function () use ($draft) {
            $version = RbiFormVersion::current();
            $this->checkVersion($version, $draft['version']);
            $template = RbiWorkbookTemplate::create(collect($draft)->only(['name', 'workbook', 'mapping'])->all());
            $version->publishRevision($version->labels ?? [], $version->extra_columns ?? [], $template->id);
        });
        return redirect()->route('municipal.rbi-form.index')->with('status', 'Excel template activated for new monthly reports.');
    }

    private function saveDraft(Request $request, array $draft): string
    {
        $token = (string) Str::uuid();
        Cache::put($this->draftKey($request, $token), $draft, now()->addHour());
        return $token;
    }

    public function reset(Request $request)
    {
        $data = $request->validate(['version' => ['required', 'integer']]);
        $version = RbiFormVersion::current();
        $this->checkVersion($version, (int) $data['version']);
        $version->publishRevision($version->labels ?? [], $version->extra_columns ?? [], null);
        return redirect()->route('municipal.rbi-form.index')->with('status', 'Built-in layout selected for new monthly reports.');
    }

    private function checkVersion(RbiFormVersion $version, int $expected): void
    {
        if ((int) $version->id !== $expected) {
            throw ValidationException::withMessages(['version' => 'The active settings have changed. Start a new preview with the current settings.']);
        }
    }

    private function draftKey(Request $request, string $token): string
    {
        return 'rbi-workbook:'.$request->user()->id.':'.$token;
    }

    private function draft(Request $request, string $token): array
    {
        $draft = Cache::get($this->draftKey($request, $token));
        abort_unless($draft, 404, 'This preview expired. Create a new preview from RBI form settings.');
        return $draft;
    }
}
