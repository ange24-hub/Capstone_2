<?php

namespace App\Services;

use App\Models\{Barangay, PopulationReportSubmission, PopulationReportTemplate, RbiFormVersion, ResidentConcern, User};

/** Reviewed bilingual questions whose answers must be looked up at request time. */
class AssistantDataQuestions
{
    private const STAFF = [User::ROLE_BARANGAY, User::ROLE_MUNICIPAL_LGU];
    private const REGISTRY = ['birth', 'family', 'solo', 'ofw'];
    private const QUESTIONS = [
        'birth' => [self::STAFF, 'How many resident records lack a valid birth date?', 'Pila ka residente ang walay balidong petsa sa pagkatawo?',
            'How many residents have a missing or invalid birth date?', 'Pila ka residente ang walay valid nga birth date?'],
        'family' => [self::STAFF, 'How many resident records have no family number?', 'Pila ka residente ang walay family number?',
            'How many residents are missing a family number?', 'Pila ka residente ang walay numero sa pamilya?'],
        'solo' => [self::STAFF, 'How many residents are recorded as solo parents?', 'Pila ka residente ang natala nga solo parent?',
            'How many solo parents are recorded?', 'Pila ka solo parent ang natala?', 'How many solo parents?', 'Pila ka solo parent?', 'Pila ka solo parents?'],
        'ofw' => [self::STAFF, 'How many residents are recorded as OFWs?', 'Pila ka residente ang natala nga OFW?',
            'How many OFWs are recorded?', 'Pila ka OFW ang natala?', 'How many OFWs?', 'Pila ka OFW?'],
        'submitted' => [[User::ROLE_BARANGAY], 'Has our barangay submitted its population report this semester?', 'Nakasumite na ba ang among barangay sa population report karong semestera?',
            'Did we submit the population summary this semester?', 'Na-submit na ba ang among population report karong semestera?'],
        'received' => [[User::ROLE_MUNICIPAL_LGU], 'How many barangays have submitted population reports this semester?', 'Pila ka barangay ang nakasumite og population report karong semestera?',
            'How many barangays submitted Form C this semester?', 'Pila ka barangay ang nakasumite sa Form C karong semestera?'],
        'population_template' => [self::STAFF, 'Which Excel template is active for the population summary?', 'Unsang Excel template ang gigamit karon para sa population summary?',
            'Which template does Form C use?', 'Unsay aktibong template sa Form C?', 'What template is used for the population report?', 'Unsay template sa population report?'],
        'rbi_template' => [self::STAFF, 'Which Excel template is active for monthly RBI reports?', 'Unsang Excel template ang gigamit karon para sa monthly RBI?',
            'Which template does the monthly RBI use?', 'Unsay aktibong template sa monthly RBI?', 'What template is used for the monthly RBI?', 'Unsay template sa monthly RBI?'],
        'review' => [[User::ROLE_RESIDENT], 'How many of my concerns are under review?', 'Pila sa akong mga concern ang gisusi pa?',
            'How many of my concerns are being reviewed?', 'Pila sa akong concern ang under review?'],
        'resolved' => [[User::ROLE_RESIDENT], 'How many of my concerns are marked resolved?', 'Pila sa akong mga concern ang gimarkahang nasulbad?',
            'How many of my concerns are resolved?', 'Pila sa akong concern ang resolved na?'],
    ];

    public static function questions(User $user): array
    {
        $questions = [];
        if (! $user->isApproved() || (! $user->hasRole(User::ROLE_MUNICIPAL_LGU) && ! $user->barangay_id)) {
            return $questions;
        }
        foreach (self::QUESTIONS as [$roles, $english, $bisaya]) {
            if (in_array($user->role, $roles, true)) array_push($questions, $english, $bisaya);
        }
        return $questions;
    }

    private static function key(string $text): string
    {
        $text = mb_strtolower(app(AssistantQuestionNormalizer::class)->normalize($text));
        $text = preg_replace('/^(?:please|palihog|palihug)\s+|\s+(?:please|palihog|palihug)$/u', '', trim($text, " \t\n\r.,?!"));
        return trim($text);
    }

    private static function match(string $question): ?array
    {
        static $keys;
        if ($keys === null) {
            $keys = [];
            foreach (self::QUESTIONS as $id => $entry) {
                foreach (array_slice($entry, 1) as $phrase) $keys[self::key($phrase)] = $id;
            }
            uksort($keys, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        }
        $key = self::key($question);
        if (isset($keys[$key])) return [$keys[$key], ''];
        foreach ($keys as $phrase => $id) {
            if (str_starts_with($key, $phrase.' ')) return [$id, substr($key, strlen($phrase) + 1)];
        }
        return null;
    }

    public function respond(User $user, string $question): ?array
    {
        $match = self::match($question);
        if (! $match) return null;
        [$id, $qualifier] = $match;
        $municipal = $user->hasRole(User::ROLE_MUNICIPAL_LGU);
        if (! $user->isApproved() || ! $user->hasAnyRole(self::QUESTIONS[$id][0]) || (! $municipal && ! $user->barangay_id)) {
            return $this->answer($id, AssistantLanguage::text('Your account does not have access to those records.'), null, null);
        }
        $area = $municipal ? null : $user->barangay;
        if (! $municipal && in_array($id, self::REGISTRY, true) && in_array($qualifier, ['in our barangay', 'in my barangay', 'sa among barangay', 'sa akong barangay'], true)) {
            $qualifier = '';
        }
        if ($qualifier !== '') {
            if (in_array($id, self::REGISTRY, true) && preg_match('/^(?:in|sa|for)\s+(?:barangay\s+|brgy\.?\s+)?(.+)$/u', $qualifier, $parts)) {
                $requested = Barangay::whereRaw('LOWER(name) = ?', [$parts[1]])->first();
                if ($requested && ($municipal || (int) $requested->id === (int) $user->barangay_id)) {
                    $area = $requested;
                } else {
                    return $this->answer($id, AssistantLanguage::text('Choose a registered barangay available to your account.'), null, null);
                }
            } else {
                return $this->answer($id, AssistantLanguage::text('I cannot apply that additional filter to this count. Please choose a question from the report questions list.'), null, null);
            }
        }
        if (in_array($id, self::REGISTRY, true)) return $this->registry($id, $area);

        if ($id === 'review' || $id === 'resolved') return $this->concerns($user, $id);
        if ($id === 'submitted' || $id === 'received') return $this->submissions($id, $area);
        return $this->template($id, $municipal);
    }

    private function concerns(User $user, string $id): array
    {
        $status = $id === 'review' ? 'under_review' : 'resolved';
        $count = ResidentConcern::where('barangay_id', $user->barangay_id)->where('resident_id', $user->id)->where('status', $status)->count();
        $reply = AssistantLanguage::text($id === 'review' ? 'Your concerns under review: :count.' : 'Your concerns marked resolved: :count.', compact('count'));
        return $this->answer($id, $reply, 'Open Concerns', route('concerns.index', compact('status')));
    }

    private function submissions(string $id, ?Barangay $area): array
    {
        $period = PopulationReportPeriod::current();
        $query = PopulationReportSubmission::receivedByMunicipal()->where($period);
        $params = ['year' => $period['report_year'], 'semester' => $period['semester']];
        if ($id === 'received') {
            $params['count'] = $query->distinct()->count('barangay_id');
            $reply = AssistantLanguage::text('Semester :semester, :year. Number of barangays that submitted a population report: :count.', $params);
        } else {
            $saved = $query->where('barangay_id', $area->id)->latest('submitted_at')->latest('id')->first(['id']);
            $params += ['area' => $area->name, 'reference' => $saved?->reference];
            $reply = AssistantLanguage::text($saved
                ? 'Barangay :area submitted its population report for semester :semester, :year. Reference :reference.'
                : 'No population report submission is recorded for Barangay :area for semester :semester, :year.', $params);
            if ($saved) return $this->answer($id, $reply, 'Open report', route('reports.population.submissions.show', $saved));
        }
        return $this->answer($id, $reply, 'Population report history', route('reports.population.submissions.index', $period));
    }

    private function template(string $id, bool $municipal): array
    {
        $population = $id === 'population_template';
        $name = $population ? PopulationReportTemplate::latestFor('summary')?->name : RbiFormVersion::current()->workbookTemplate?->name;
        $reply = AssistantLanguage::text($population ? 'New population summaries use the Excel layout “:name”.' : 'New monthly RBI reports use the Excel layout “:name”.',
            ['name' => $name ?? AssistantLanguage::text('Built-in layout')]);
        $route = $municipal ? ($population ? 'municipal.population-template.index' : 'municipal.rbi-form.index')
            : ($population ? 'reports.population' : 'barangay.rbi-updates.residents');
        return $this->answer($id, $reply, $municipal ? 'Open template settings' : 'Open report', route($route));
    }

    private function registry(string $id, ?Barangay $area): array
    {
        $report = app(PopulationSummary::class)->build($area?->id, 'summary');
        $params = ['area' => $area ? 'Barangay '.$area->name : Barangay::MUNICIPALITY, 'date' => $report['generatedAt']->format('Y-m-d'),
            'total' => number_format($report['totalRecords'])];
        $intro = AssistantLanguage::text('Active resident records for :area as of :date: :total.', $params);
        if (! $report['totalRecords']) {
            $line = AssistantLanguage::text('There are no encoded active resident records in this scope.');
        } elseif ($id === 'birth' || $id === 'family') {
            $count = $id === 'birth' ? $report['ages']['Unknown / invalid birth date'] : $report['recordsWithoutFamily'];
            $line = AssistantLanguage::text($id === 'birth' ? 'Records without a valid birth date: :count.' : 'Records without a family number: :count.', ['count' => number_format($count)]);
        } else {
            $sector = $id === 'solo' ? 'Solo Parents' : 'Overseas Filipino Workers (OFWs)';
            $row = collect($report['monitoring']['sectors'])->firstWhere('label', $sector);
            $params['sector'] = AssistantLanguage::text($sector);
            $params['count'] = number_format($row['total']);
            $line = AssistantLanguage::text($row['available'] ? ':sector: :count explicitly tagged records.' : ':sector: not recorded in Form C. The actual count is unknown.', $params);
        }
        return $this->answer($id, $intro."\n".$line, 'Open population reports', route('reports.population', array_filter(['barangay_id' => $area?->id])));
    }

    private function answer(string $id, string $reply, ?string $label, ?string $url): array
    {
        return ['reply' => $reply, 'data_question' => $id, 'scope' => AssistantLanguage::text('RBIM system only'),
            'mode' => $url ? 'database_summary' : 'system_guidance', 'suggestions' => [],
            'actions' => $url ? [['label' => AssistantLanguage::text($label), 'url' => $url]] : []];
    }
}
