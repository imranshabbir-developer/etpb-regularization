<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\PossessionDetail;
use App\Models\Property;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Correction of wrong entries — the Chairman's power under the November 2026
 * decisions (`records.correct`). Only descriptive particulars are open to
 * correction here. Dates and figures that drive eligibility, rent or arrears
 * stay with their own statutory process, so a correction can never silently
 * restate a decision already taken. Every change is written to the audit log
 * with its old and new values and the reason given.
 */
class CorrectionController extends Controller
{
    private const TYPES = ['OPEN_PLOT', 'RESIDENTIAL', 'COMMERCIAL', 'RESIDENTIAL_CUM_COMMERCIAL', 'OTHER'];

    /** Field => validation rules, grouped by the record they belong to. */
    private function fields(): array
    {
        return [
            'applicant' => [
                'full_name'      => ['required', 'string', 'max:150'],
                'parentage_type' => ['required', Rule::in(['FATHER', 'HUSBAND'])],
                'parentage_name' => ['required', 'string', 'max:150'],
                'cnic'           => ['required', 'digits:13'],
                'contact'        => ['required', 'string', 'max:20'],
                'email'          => ['nullable', 'email', 'max:150'],
                'postal_address' => ['required', 'string', 'max:500'],
            ],
            'property' => [
                'property_no'      => ['nullable', 'string', 'max:60'],
                'sub_unit_no'      => ['nullable', 'string', 'max:60'],
                'property_type'    => ['required', Rule::in(self::TYPES)],
                'usage_type'       => ['required', Rule::in(self::TYPES)],
                'address'          => ['required', 'string', 'max:500'],
                'city'             => ['nullable', 'string', 'max:120'],
                'khewat_no'        => ['nullable', 'string', 'max:40'],
                'khatooni_no'      => ['nullable', 'string', 'max:40'],
                'khasra_no'        => ['nullable', 'string', 'max:40'],
                'survey_no'        => ['nullable', 'string', 'max:60'],
                'number_of_floors' => ['nullable', 'integer', 'min:0', 'max:100'],
            ],
            'possession' => [
                'possession_description' => ['nullable', 'string', 'max:2000'],
                'court_name'             => ['nullable', 'string', 'max:200'],
                'judicial_reference'     => ['nullable', 'string', 'max:150'],
                'judgment_gist'          => ['nullable', 'string', 'max:700'],
            ],
        ];
    }

    public function edit(Request $request, Application $application): View
    {
        $application->load(['applicant', 'property', 'possession']);

        $history = DB::table('audit_logs')
            ->where('event', 'corrected')
            ->where(function ($q) use ($application) {
                $q->where(fn ($w) => $w->where('auditable_type', Application::class)->where('auditable_id', $application->id))
                  ->orWhere(fn ($w) => $w->where('auditable_type', Applicant::class)->where('auditable_id', $application->applicant_id))
                  ->orWhere(fn ($w) => $w->where('auditable_type', Property::class)->where('auditable_id', $application->property_id))
                  ->orWhere(fn ($w) => $w->where('auditable_type', PossessionDetail::class)
                                         ->where('auditable_id', $application->possession?->id ?? 0));
            })
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        return view('corrections.edit', [
            'application' => $application,
            'history'     => $history,
            'types'       => self::TYPES,
        ]);
    }

    public function update(Request $request, Application $application): RedirectResponse
    {
        $application->load(['applicant', 'property', 'possession']);
        $groups = $this->fields();

        $rules = ['correction_reason' => ['required', 'string', 'min:20', 'max:2000']];
        foreach ($groups as $group => $fields) {
            if ($group === 'possession' && ! $application->possession) {
                continue;
            }
            foreach ($fields as $field => $r) {
                $rules["{$group}.{$field}"] = $r;
            }
        }

        $data = $request->validate($rules, [
            'correction_reason.required' => __('Record why the entry is being corrected.'),
            'correction_reason.min'      => __('Give the reason for the correction in at least 20 characters.'),
        ]);

        $records = [
            'applicant'  => $application->applicant,
            'property'   => $application->property,
            'possession' => $application->possession,
        ];

        $changed = 0;
        $user = $request->user();

        DB::transaction(function () use ($records, $data, $groups, $request, $user, &$changed) {
            foreach ($records as $group => $model) {
                if (! $model || ! isset($data[$group])) {
                    continue;
                }

                $old = [];
                $new = [];
                foreach (array_keys($groups[$group]) as $field) {
                    $value = $data[$group][$field] ?? null;
                    $value = is_string($value) ? trim($value) : $value;
                    $value = $value === '' ? null : $value;

                    if ((string) ($model->{$field} ?? '') !== (string) ($value ?? '')) {
                        $old[$field] = $model->{$field};
                        $new[$field] = $value;
                    }
                }

                if ($new === []) {
                    continue;
                }

                $model->forceFill($new)->save();
                $changed += count($new);

                DB::table('audit_logs')->insert([
                    'auditable_type' => $model::class,
                    'auditable_id'   => $model->id,
                    'table_name'     => $model->getTable(),
                    'event'          => 'corrected',
                    'old_values'     => json_encode($old, JSON_UNESCAPED_UNICODE),
                    'new_values'     => json_encode($new, JSON_UNESCAPED_UNICODE),
                    'user_id'        => $user->id,
                    'user_name'      => $user->name,
                    'user_role'      => $user->primaryRole()?->code,
                    'ip_address'     => $request->ip(),
                    'user_agent'     => mb_substr((string) $request->userAgent(), 0, 255),
                    'url'            => mb_substr($request->fullUrl(), 0, 500),
                    'method'         => $request->method(),
                    'description'    => $data['correction_reason'],
                    'created_at'     => now(),
                ]);
            }
        });

        if ($changed === 0) {
            return back()->withInput()->with('warning', __('Nothing was changed, so no correction was recorded.'));
        }

        return redirect()->route('corrections.edit', $application)
            ->with('status', __(':count field(s) corrected and recorded in the audit log.', ['count' => $changed]));
    }
}
