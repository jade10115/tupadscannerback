<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CsmResponse;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class CsmController extends Controller
{
    private const SQD = [
        0 => 'I am satisfied with the service that I availed.',
        1 => 'I spent a reasonable amount of time for my transaction.',
        2 => "The office followed the transaction's requirements and steps based on the information provided.",
        3 => 'The steps (including payment) I needed to do for my transaction were easy and simple.',
        4 => "I easily found information about my transaction from the office's website.",
        5 => 'I paid a reasonable amount of fees for my transaction.',
        6 => 'I am confident my online transaction was secure.',
        7 => "The office's online support was available, and (if asked questions) online support was quick to respond.",
        8 => 'I got what I needed from the government office, or (if denied) denial of request was sufficiently explained to me.',
    ];

    // =====================================================================
    // PUBLIC
    // =====================================================================

    /** GET /public/csm/options : office and service suggestions for the survey form */
    public function options()
    {
        $offices  = [];
        $services = [];

        if (Schema::hasTable('landing_contents')) {
            $offices = DB::table('landing_contents')->where('type', 'office')->where('is_published', true)
                ->orderBy('sort_order')->pluck('title')->all();
            $services = DB::table('landing_contents')->whereIn('type', ['program', 'flagship'])->where('is_published', true)
                ->orderBy('type')->orderBy('sort_order')->pluck('title')->all();
        }

        if (!$offices) {
            $offices = ['DOLE Regional Office No. VIII'];
        }
        if (!$services) {
            $services = ['TUPAD', 'SPES', 'GIP', 'JobStart', 'SEnA', 'Labor Standards', 'Others'];
        }

        return response()->json(['offices' => array_values($offices), 'services' => array_values($services)]);
    }

    /**
     * GET /public/csm/summary : AGGREGATE results only (no names, addresses,
     * emails, suggestions or individual rows) for the public feedback page.
     */
    public function publicSummary(Request $request)
    {
        $payload = $this->summary($request)->getData(true);

        unset($payload['recent']);
        $payload['filters'] = ['offices' => $payload['filters']['offices'] ?? [], 'services' => $payload['filters']['services'] ?? []];
        $payload['totals']['with_suggestions'] = 0;

        return response()->json($payload);
    }

    /** POST /public/csm : walk-in client submits the form (no login) */
    public function store(Request $request)
    {
        // honeypot: real people never fill this hidden field
        if (filled($request->input('website'))) {
            return response()->json(['success' => true, 'control_no' => 'CSM-' . now()->format('Ymd') . '-0000'], 201);
        }

        $rules = [
            'office'             => 'required|string|max:255',
            'service'            => 'required|string|max:255',
            'transaction_number' => 'nullable|string|max:50',
            'client_type'        => ['required', Rule::in(['citizen', 'business', 'government'])],
            'response_date'      => 'required|date|before_or_equal:today',
            'sex'                => ['required', Rule::in(['male', 'female'])],
            'age'                => 'required|integer|min:1|max:120',
            'name'               => 'nullable|string|max:255',
            'address'            => 'nullable|string|max:255',
            'cc1'                => 'required|integer|between:1,4',
            'cc2'                => 'required|integer|between:1,5',
            'cc3'                => 'required|integer|between:1,4',
            'suggestions'        => 'nullable|string|max:3000',
            'email'              => 'nullable|email|max:255',
        ];
        for ($i = 0; $i <= 8; $i++) {
            $rules["sqd{$i}"] = 'present|nullable|integer|between:1,5';
        }

        $data = $request->validate($rules);

        // Not aware of the Citizen's Charter => CC2 and CC3 are Not Applicable
        if ((int) $data['cc1'] === 4) {
            $data['cc2'] = 5;
            $data['cc3'] = 4;
        }

        foreach (['name', 'address', 'suggestions', 'email', 'transaction_number'] as $k) {
            $data[$k] = isset($data[$k]) && trim((string) $data[$k]) !== '' ? trim($data[$k]) : null;
        }

        $created = null;
        for ($try = 0; $try < 5 && !$created; $try++) {
            $seq = CsmResponse::whereDate('created_at', now()->toDateString())->count() + 1 + $try;
            $data['control_no'] = 'CSM-' . now()->format('Ymd') . '-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

            try {
                $created = CsmResponse::create($data);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($try === 4) {
                    throw $e; // not a duplicate control number problem
                }
            }
        }

        return response()->json(['success' => true, 'control_no' => $created->control_no], 201);
    }

    // =====================================================================
    // STAFF (auth:sanctum)
    // =====================================================================

    /**
     * GET /csm/summary?period=daily|weekly|monthly&date=YYYY-MM-DD&office=&service=
     */
    public function summary(Request $request)
    {
        $request->validate([
            'period'  => ['nullable', Rule::in(['daily', 'weekly', 'monthly'])],
            'date'    => 'nullable|date',
            'office'  => 'nullable|string',
            'service' => 'nullable|string',
        ]);

        $period = $request->input('period', 'daily');
        $anchor = Carbon::parse($request->input('date', now()->toDateString()))->startOfDay();

        [$from, $to, $label] = $this->rangeFor($period, $anchor);
        [$buckets, $trendFrom] = $this->bucketsFor($period, $from);

        $base = CsmResponse::query();
        if ($request->filled('office')) {
            $base->where('office', $request->office);
        }
        if ($request->filled('service')) {
            $base->where('service', $request->service);
        }

        $rows = (clone $base)
            ->whereBetween('response_date', [$trendFrom->toDateString(), $to->toDateString()])
            ->orderBy('response_date')->orderBy('id')
            ->get();

        $inRange = $rows->filter(fn ($r) => $r->response_date->between($from, $to))->values();

        // ---- trend
        $trend = [];
        foreach ($buckets as $b) {
            $set = $rows->filter(fn ($r) => $r->response_date->between($b['start'], $b['end']));
            [$pct, $mean] = $this->pooled($set);
            $trend[] = [
                'key'   => $b['key'],
                'label' => $b['label'],
                'count' => $set->count(),
                'pct'   => $pct,
                'mean'  => $mean,
            ];
        }

        // ---- SQD table
        $sqd = [];
        foreach (self::SQD as $i => $text) {
            $answers = $inRange->map(fn ($r) => $r->{"sqd{$i}"});
            $applicable = $answers->filter(fn ($v) => $v !== null);
            $n = $applicable->count();
            $sqd[] = [
                'code'         => "SQD{$i}",
                'label'        => $text,
                'n'            => $n,
                'satisfied_pct' => $n ? round($applicable->filter(fn ($v) => $v >= 4)->count() / $n * 100, 1) : null,
                'mean'         => $n ? round($applicable->avg(), 2) : null,
                'dist'         => [
                    '5'  => $applicable->filter(fn ($v) => $v == 5)->count(),
                    '4'  => $applicable->filter(fn ($v) => $v == 4)->count(),
                    '3'  => $applicable->filter(fn ($v) => $v == 3)->count(),
                    '2'  => $applicable->filter(fn ($v) => $v == 2)->count(),
                    '1'  => $applicable->filter(fn ($v) => $v == 1)->count(),
                    'na' => $answers->count() - $n,
                ],
            ];
        }

        [$overallPct, $overallMean] = $this->pooled($inRange);

        $count = $inRange->count();
        $aware = $inRange->filter(fn ($r) => $r->cc1 >= 1 && $r->cc1 <= 3)->count();
        $cc3Rows = $inRange->filter(fn ($r) => $r->cc3 >= 1 && $r->cc3 <= 3);
        $helped = $cc3Rows->filter(fn ($r) => $r->cc3 <= 2)->count();

        $age = ['Under 18' => 0, '18 - 30' => 0, '31 - 45' => 0, '46 - 59' => 0, '60 and above' => 0];
        foreach ($inRange as $r) {
            $a = (int) $r->age;
            $k = $a < 18 ? 'Under 18' : ($a <= 30 ? '18 - 30' : ($a <= 45 ? '31 - 45' : ($a <= 59 ? '46 - 59' : '60 and above')));
            $age[$k]++;
        }

        $tally = fn (string $col, array $keys) => collect($keys)->mapWithKeys(
            fn ($k) => [(string) $k => $inRange->filter(fn ($r) => (string) $r->{$col} === (string) $k)->count()]
        )->all();

        $recent = $inRange->sortByDesc('id')->take(50)->values()->map(fn ($r) => [
            'id'            => $r->id,
            'control_no'    => $r->control_no,
            'date'          => $r->response_date->format('Y-m-d'),
            'office'        => $r->office,
            'service'       => $r->service,
            'client_type'   => $r->client_type,
            'sex'           => $r->sex,
            'age'           => $r->age,
            'name'          => $r->name,
            'sqd0'          => $r->sqd0,
            'suggestions'   => $r->suggestions,
        ]);

        return response()->json([
            'range'   => ['period' => $period, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'label' => $label],
            'totals'  => [
                'count'        => $count,
                'overall_pct'  => $overallPct,
                'overall_mean' => $overallMean,
                'sqd0_mean'    => $count ? ($inRange->whereNotNull('sqd0')->avg('sqd0') !== null ? round($inRange->whereNotNull('sqd0')->avg('sqd0'), 2) : null) : null,
                'cc_aware_pct' => $count ? round($aware / $count * 100, 1) : null,
                'cc_helped_pct' => $cc3Rows->count() ? round($helped / $cc3Rows->count() * 100, 1) : null,
                'with_suggestions' => $inRange->filter(fn ($r) => filled($r->suggestions))->count(),
            ],
            'sqd'     => $sqd,
            'cc1'     => $tally('cc1', [1, 2, 3, 4]),
            'cc2'     => $tally('cc2', [1, 2, 3, 4, 5]),
            'cc3'     => $tally('cc3', [1, 2, 3, 4]),
            'client_types' => $tally('client_type', ['citizen', 'business', 'government']),
            'sex'     => $tally('sex', ['male', 'female']),
            'age_groups' => $age,
            'trend'   => $trend,
            'recent'  => $recent,
            'filters' => [
                'offices'  => CsmResponse::query()->distinct()->orderBy('office')->pluck('office')->all(),
                'services' => CsmResponse::query()->distinct()->orderBy('service')->pluck('service')->all(),
            ],
        ]);
    }

    /** GET /csm/export?period=&date=&office=&service=  -> CSV of the selected range */
    public function export(Request $request)
    {
        $request->validate([
            'period' => ['nullable', Rule::in(['daily', 'weekly', 'monthly'])],
            'date'   => 'nullable|date',
        ]);

        $period = $request->input('period', 'daily');
        $anchor = Carbon::parse($request->input('date', now()->toDateString()))->startOfDay();
        [$from, $to] = $this->rangeFor($period, $anchor);

        $q = CsmResponse::query()->whereBetween('response_date', [$from->toDateString(), $to->toDateString()]);
        if ($request->filled('office')) {
            $q->where('office', $request->office);
        }
        if ($request->filled('service')) {
            $q->where('service', $request->service);
        }

        $filename = "csm-{$period}-{$from->toDateString()}" . ($period === 'daily' ? '' : "-to-{$to->toDateString()}") . '.csv';

        return response()->streamDownload(function () use ($q) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel-friendly UTF-8
            fputcsv($out, array_merge(
                ['Control No', 'Date', 'Office', 'Service', 'Transaction No', 'Client Type', 'Sex', 'Age', 'Name', 'Address', 'CC1', 'CC2', 'CC3'],
                array_map(fn ($i) => "SQD{$i}", range(0, 8)),
                ['Suggestions', 'Email']
            ));

            $q->orderBy('response_date')->orderBy('id')->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $r) {
                    fputcsv($out, array_merge(
                        [$r->control_no, $r->response_date->format('Y-m-d'), $r->office, $r->service, $r->transaction_number, $r->client_type, $r->sex, $r->age, $r->name, $r->address, $r->cc1, $r->cc2, $r->cc3],
                        array_map(fn ($i) => $r->{"sqd{$i}"} ?? 'N/A', range(0, 8)),
                        [$r->suggestions, $r->email]
                    ));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /csm/responses/{id} : full response */
    public function show($id)
    {
        return response()->json(CsmResponse::findOrFail($id));
    }

    /** DELETE /csm/responses/{id} (administrators only) */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $isAdmin = $user && (
            (method_exists($user, 'isAdmin') && $user->isAdmin())
            || in_array(strtolower((string) ($user->role ?? '')), ['admin', 'administrator', 'superadmin', 'super admin'], true)
        );
        abort_unless($isAdmin, 403, 'Only administrators can delete survey responses.');

        CsmResponse::findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    // =====================================================================
    // helpers
    // =====================================================================

    /** @return array{0:Carbon,1:Carbon,2:string} */
    private function rangeFor(string $period, Carbon $anchor): array
    {
        if ($period === 'weekly') {
            $from = $anchor->copy()->startOfWeek(Carbon::MONDAY);
            $to   = $from->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();
            return [$from, $to, $from->format('M j') . ' - ' . $to->format('M j, Y')];
        }

        if ($period === 'monthly') {
            $from = $anchor->copy()->startOfMonth();
            $to   = $anchor->copy()->endOfMonth()->startOfDay();
            return [$from, $to, $from->format('F Y')];
        }

        return [$anchor->copy(), $anchor->copy(), $anchor->format('l, F j, Y')];
    }

    /**
     * Buckets for the trend chart that END at the selected period.
     * daily = last 14 days, weekly = last 8 weeks, monthly = last 12 months.
     *
     * @return array{0:array<int,array<string,mixed>>,1:Carbon}
     */
    private function bucketsFor(string $period, Carbon $periodFrom): array
    {
        $buckets = [];

        if ($period === 'weekly') {
            for ($i = 7; $i >= 0; $i--) {
                $s = $periodFrom->copy()->subWeeks($i);
                $buckets[] = ['key' => $s->toDateString(), 'label' => $s->format('M j'), 'start' => $s, 'end' => $s->copy()->addDays(6)];
            }
        } elseif ($period === 'monthly') {
            for ($i = 11; $i >= 0; $i--) {
                $s = $periodFrom->copy()->subMonthsNoOverflow($i)->startOfMonth();
                $buckets[] = ['key' => $s->format('Y-m'), 'label' => $s->format('M Y'), 'start' => $s, 'end' => $s->copy()->endOfMonth()->startOfDay()];
            }
        } else {
            for ($i = 13; $i >= 0; $i--) {
                $s = $periodFrom->copy()->subDays($i);
                $buckets[] = ['key' => $s->toDateString(), 'label' => $s->format('M j'), 'start' => $s, 'end' => $s->copy()];
            }
        }

        return [$buckets, $buckets[0]['start']->copy()];
    }

    /**
     * Pooled satisfaction across SQD0-8 for a set of responses.
     * pct  = share of applicable answers that are Agree / Strongly Agree
     * mean = average of applicable answers (1-5)
     *
     * @return array{0:?float,1:?float}
     */
    private function pooled($rows): array
    {
        $vals = [];
        foreach ($rows as $r) {
            for ($i = 0; $i <= 8; $i++) {
                $v = $r->{"sqd{$i}"};
                if ($v !== null) {
                    $vals[] = (int) $v;
                }
            }
        }

        if (!$vals) {
            return [null, null];
        }

        $sat = count(array_filter($vals, fn ($v) => $v >= 4));

        return [round($sat / count($vals) * 100, 1), round(array_sum($vals) / count($vals), 2)];
    }
}