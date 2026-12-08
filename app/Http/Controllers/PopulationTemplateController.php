<?php

namespace App\Http\Controllers;

use App\Models\PopulationReportTemplate;
use App\Services\PopulationSummary;
use App\Services\PopulationTemplateLayout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PopulationTemplateController extends Controller
{
    public function index(Request $request)
    {
        $section = $this->section($request);
        return view('municipal.population-template', ['section' => $section, 'sections' => PopulationSummary::SECTIONS,
            'active' => PopulationReportTemplate::latestFor($section)]);
    }

    public function sample(Request $request, PopulationTemplateLayout $layout)
    {
        $section = $this->section($request);
        return response($layout->sample($section), 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="population-'.$section.'-defense-sample.xlsx"']);
    }

    public function upload(Request $request, PopulationTemplateLayout $layout)
    {
        $section = $this->section($request);
        $data = $request->validate(['workbook' => ['required','file','extensions:xlsx','max:2048'], 'revision' => ['required','integer','min:0']]);
        $file = $data['workbook'];
        $bytes = $file->get();
        $mapping = $layout->detect($file->getRealPath(), $section);
        $name = Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 120, '') ?: 'Population report';
        $revision = (int) $data['revision'];
        $issue = null;
        try {
            $layout->validateMapping($section, $bytes, $mapping);
        } catch (ValidationException $error) {
            $issue = $error->getMessage();
        }
        if (! $mapping['unknown'] && ! $issue) {
            return $this->publish($section, $revision, $name, $bytes, $mapping);
        }
        $token = (string) Str::uuid();
        Cache::put($this->key($request, $token), compact('section','revision','name','mapping','issue') + ['workbook' => base64_encode($bytes)], now()->addHour());
        return redirect()->route('municipal.population-template.match', $token);
    }

    public function matchFields(Request $request, string $token, PopulationTemplateLayout $layout)
    {
        $draft = Cache::get($this->key($request, $token));
        abort_unless($draft, 404, 'The upload expired. Upload the file again.');
        $fields = $layout->fields($draft['section']);
        if ($request->isMethod('get')) {
            return view('municipal.population-template-match', compact('draft','fields','token'));
        }
        $rules = ['capacity' => ['required','integer','between:1,1000'], 'extra' => ['nullable','array','max:200'],
            'extra.*.ref' => ['nullable','string','max:10'], 'extra.*.field' => ['nullable',Rule::in(array_keys($fields))]];
        $choices = Rule::in([...array_keys($fields), 'skip']);
        $mapping = $draft['mapping'];
        $targets = $mapping['cells'] + $mapping['unknown'];
        foreach ($targets as $ref => $_) $rules['answers.'.$ref] = ['required', $choices];
        $data = $request->validate($rules);
        $mapping = ['cells' => [], 'capacity' => (int) $data['capacity']];
        foreach (array_keys($targets) as $ref) {
            $field = $data['answers'][$ref];
            if ($field !== 'skip') $mapping['cells'][$ref] = $field;
        }
        foreach ($data['extra'] ?? [] as $entry) {
            $ref = strtoupper($entry['ref'] ?? '');
            $field = $entry['field'] ?? '';
            if ($ref === '' && $field === '') continue;
            if (! $ref || ! $field || isset($mapping['cells'][$ref])) {
                throw ValidationException::withMessages(['extra' => 'Choose a field and a separate blank cell for every extra answer.']);
            }
            $mapping['cells'][$ref] = $field;
        }
        $bytes = base64_decode($draft['workbook']);
        $layout->validateMapping($draft['section'], $bytes, $mapping);
        $response = $this->publish($draft['section'], $draft['revision'], $draft['name'], $bytes, $mapping);
        Cache::forget($this->key($request, $token));
        return $response;
    }

    public function reset(Request $request)
    {
        $section = $this->section($request);
        $data = $request->validate(['revision' => ['required','integer','min:0']]);
        PopulationReportTemplate::publish($section, (int) $data['revision'], null, null, null);
        return redirect()->route('municipal.population-template.index', compact('section'))->with('status', 'Built-in Excel layout selected.');
    }

    private function publish(string $section, int $revision, string $name, string $bytes, array $mapping)
    {
        unset($mapping['unknown']);
        PopulationReportTemplate::publish($section, $revision, $name, $bytes, $mapping);
        return redirect()->route('municipal.population-template.index', compact('section'))->with('status', 'Excel template activated for this report type.');
    }

    private function section(Request $request): string
    {
        return $request->validate(['section' => ['sometimes','required', Rule::in(array_keys(PopulationSummary::SECTIONS))]])['section'] ?? 'summary';
    }

    private function key(Request $request, string $token): string
    {
        return 'population-template:'.$request->user()->id.':'.$token;
    }
}
