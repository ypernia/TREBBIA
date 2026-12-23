<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Client;
use App\Models\ClinicalChart;
use App\Models\ClinicalRecord;
use App\Models\ClinicalTreatment;
use App\Models\Professional;
use App\Support\ClinicalAccess;
use App\Support\ClinicalForms;
use App\Support\ModuleAvailability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class ClinicalRecordController extends Controller
{
    public const FIELDS = [
        'reason_for_visit' => 'Motivo de consulta',
        'subjective' => 'Enfermedad actual y antecedentes',
        'pain_scale' => 'Intensidad del dolor (0 a 10)',
        'objective' => 'Hallazgos y mediciones',
        'assessment' => 'Valoración funcional',
        'diagnosis' => 'Impresión diagnóstica',
        'treatment_plan' => 'Objetivos y plan de tratamiento',
        'evolution' => 'Evolución',
        'recommendations' => 'Recomendaciones',
        'next_steps' => 'Próximos pasos',
    ];

    public const KINDS = ['initial' => 'Valoración inicial', 'progress' => 'Evolución', 'review' => 'Reevaluación', 'discharge' => 'Alta'];

    public function __construct(private ClinicalAccess $access, private ClinicalForms $forms) {}

    public function index(Request $request)
    {
        $business = app('activeBusiness');
        $writable = $this->writable();
        $professional = $this->professional(read: true, hideUnavailable: true);
        $charts = $this->access->charts($professional);
        abort_if(! $writable && ! $charts->exists(), 404);
        $records = ClinicalRecord::whereIn('clinical_chart_id', (clone $charts)->select('id'));
        $treatments = ClinicalTreatment::whereIn('clinical_chart_id', (clone $charts)->select('id'));
        $search = trim($request->validate(['q' => 'nullable|string|max:140'])['q'] ?? '');
        $this->access->audit($professional, $search === '' ? 'list' : 'search');

        return response()->view('clinical-records.index', [
            'business' => $business,
            'search' => $search,
            'charts' => $charts->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->whereHas('client', fn ($query) => $this->searchClients($query, $search));
                    if (preg_match('/^(?:HC-)?(\d{1,12})$/i', $search, $matches)) {
                        $query->orWhere('number', (int) $matches[1]);
                    }
                });
            })->with(['client', 'latestRecord.professional'])
                ->withCount(['treatments as active_treatments_count' => fn ($query) => $query->where('status', 'active')])
                ->orderByDesc('number')->paginate(15)->withQueryString(),
            'stats' => [
                'Pacientes con expediente' => (clone $charts)->count(),
                'Tratamientos activos' => (clone $treatments)->where('status', 'active')->count(),
                'Atenciones de hoy' => (clone $records)->where('status', 'final')->whereNull('original_record_id')->where('record_date', now($business->timezone)->toDateString())->count(),
                'Borradores propios' => (clone $records)->where('author_id', $professional->user_id)->where('status', 'draft')->count(),
                'Tratamientos finalizados' => (clone $treatments)->where('status', 'finished')->count(),
            ],
            'managesTemplates' => $this->managesTemplates(),
            'writable' => $writable,
        ])->header('Cache-Control', 'no-store');
    }

    public function patients(Request $request)
    {
        $professional = $this->professional();
        $search = $request->validate(['q' => 'required|string|min:2|max:140'])['q'];
        $this->access->audit($professional, 'patient_search');

        return response()->json($this->searchClients(app('activeBusiness')->clients(), $search)
            ->where('is_active', true)->orderBy('name')->limit(12)
            ->get(['id', 'name', 'document_number', 'phone', 'email', 'birthdate']))
            ->header('Cache-Control', 'no-store');
    }

    public function patientContext(Client $cliente)
    {
        $professional = $this->professional();
        abort_unless($cliente->business_id === $professional->business_id && $cliente->is_active, 404);
        $chart = $this->access->charts($professional)->where('client_id', $cliente->id)->first();
        $this->access->audit($professional, 'patient_selected', $chart, context: ['client_id' => $cliente->id]);

        return response()->json([
            'number' => $chart?->identifier(),
            'url' => $chart ? route('clinical-records.show', $chart) : null,
            'treatments' => $chart?->treatments()->where('professional_id', $professional->id)->where('status', 'active')
                ->orderBy('name')->get(['id', 'name']) ?? [],
        ])->header('Cache-Control', 'no-store');
    }

    public function newPatient(Request $request)
    {
        $professional = $this->professional();
        $data = $request->validate([
            'name' => 'required|string|max:140',
            'document_number' => 'required|string|max:80',
            'email' => 'nullable|email|max:180',
            'phone' => 'nullable|string|max:60',
            'birthdate' => 'nullable|date_format:Y-m-d|before_or_equal:today',
        ]);
        $business = app('activeBusiness');

        $client = DB::transaction(function () use ($business, $data, $professional) {
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            if ($business->clients()->withTrashed()->where('document_number', $data['document_number'])->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['document_number' => 'Ya existe un paciente con ese documento. Busca su ficha en Clientes.']);
            }
            $client = $business->clients()->create($data + ['is_active' => true]);
            $this->access->audit($professional, 'patient_created', context: ['client_id' => $client->id]);

            return $client;
        });

        return response()->json($client->only(['id', 'name', 'document_number', 'phone', 'email', 'birthdate']), 201)
            ->header('Cache-Control', 'no-store');
    }

    public function create(Request $request)
    {
        $professional = $this->professional();
        $business = app('activeBusiness');
        $appointment = $request->filled('appointment_id')
            ? $business->appointments()->where('professional_id', $professional->id)
                ->where('status', '!=', Appointment::STATUS_CANCELLED)->with('service')->findOrFail($request->integer('appointment_id'))
            : null;
        $patientId = $appointment?->client_id ?? (old('client_id') ?: $request->integer('client_id'));
        $patient = $patientId ? $business->clients()->where('is_active', true)->findOrFail($patientId) : null;
        abort_if($appointment && ! $patient, 404);
        $chart = $patient ? $this->access->charts($professional)->where('client_id', $patient->id)->first() : null;
        $this->access->audit($professional, 'form_opened', $chart, context: $patient ? ['client_id' => $patient->id] : []);

        return $this->form($professional, $chart, $patient, $appointment);
    }

    public function show(ClinicalChart $clinicalChart)
    {
        $professional = $this->professional(read: true);
        $chart = $this->access->charts($professional)->with('client')->findOrFail($clinicalChart->id);
        $filter = request()->validate(['status' => 'nullable|in:draft,final', 'from' => 'nullable|date_format:Y-m-d']);
        $records = $chart->records()->where('business_id', $professional->business_id)
            ->where(fn ($query) => $query->where('status', 'final')->orWhere('author_id', $professional->user_id)
                ->orWhereNull('author_id'))
            ->when($filter['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filter['from'] ?? null, fn ($query, $from) => $query->where('record_date', '>=', $from))
            ->with(['professional', 'appointment.service'])->latest('record_date')->latest('id')->paginate(12)->withQueryString();
        $this->access->audit($professional, 'chart_viewed', $chart, context: ['record_ids' => $records->pluck('id')->all()]);

        return response()->view('clinical-records.show', [
            'business' => app('activeBusiness'), 'chart' => $chart, 'records' => $records,
            'writable' => $this->writable(),
            'professional' => $professional,
            'treatments' => $chart->treatments()->with('professional')->withCount(['records as completed_sessions' => fn ($query) => $query
                ->where('status', 'final')->whereNull('original_record_id')->whereNotIn('kind', ['discharge'])])->latest('started_on')->get(),
        ])->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, ?Client $cliente = null)
    {
        $business = app('activeBusiness');
        abort_if($cliente && $cliente->business_id !== $business->id, 404);
        $professional = $this->professional();
        $patient = $cliente ?? $business->clients()->findOrFail($request->validate(['client_id' => 'required|integer'])['client_id']);
        abort_unless($patient->is_active, 404);
        $payload = $this->payload($request);
        $draftKey = $request->validate(['draft_key' => 'nullable|uuid'])['draft_key'] ?? null;
        $templateToken = $request->validate(['template_version' => 'nullable|string|max:1000'])['template_version'] ?? null;
        [$schema, $version] = $this->template($payload['kind'], $templateToken);
        $payload['template_schema'] = $schema;
        $payload['clinical_template_version_id'] = $version;
        $payload['template_answers'] = $this->forms->answers($schema, $request->input('answers') ?? [], $payload['status'] === 'final');
        $appointment = $this->appointment($request, $professional, $patient);
        $choice = $request->validate([
            'treatment_id' => 'nullable|integer',
            'treatment_name' => 'nullable|string|max:140',
            'specialty' => 'required_with:treatment_name|nullable|string|max:100',
            'planned_sessions' => 'nullable|integer|min:1|max:1000',
        ]);

        [$chart, $record] = DB::transaction(function () use ($business, $patient, $professional, $payload, $choice, $appointment, $draftKey) {
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            if ($draftKey && $business->clinicalRecords()->where('draft_key', $draftKey)->exists()) {
                abort(409, 'Ya existe un borrador para este formulario. Ábrelo desde Historia Clínica.');
            }
            $chart = ClinicalChart::where('business_id', $business->id)->where('client_id', $patient->id)->first();
            if ($chart) {
                abort_unless($this->access->charts($professional)->whereKey($chart->id)->exists(), 404);
            } else {
                $number = ClinicalChart::where('business_id', $business->id)->orderByDesc('number')->lockForUpdate()->value('number');
                $chart = ClinicalChart::create(['business_id' => $business->id, 'client_id' => $patient->id, 'number' => $number + 1]);
                $chart->professionals()->attach($professional->id, ['user_id' => $professional->user_id]);
                $this->access->audit($professional, 'chart_created', $chart);
            }
            $treatment = null;
            if (! empty($choice['treatment_id'])) {
                $treatment = $chart->treatments()->where('professional_id', $professional->id)->where('status', 'active')
                    ->lockForUpdate()->findOrFail($choice['treatment_id']);
            } elseif (! empty($choice['treatment_name'])) {
                $treatment = $chart->treatments()->create([
                    'name' => $choice['treatment_name'], 'specialty' => $choice['specialty'],
                    'planned_sessions' => $choice['planned_sessions'] ?? null, 'professional_id' => $professional->id,
                    'started_on' => $payload['record_date'],
                ]);
                $this->access->audit($professional, 'treatment_created', $chart, context: ['treatment_id' => $treatment->id]);
            }
            $record = $chart->records()->create($payload + [
                'business_id' => $business->id, 'client_id' => $patient->id,
                'author_id' => $professional->user_id, 'professional_id' => $professional->id,
                'appointment_id' => $appointment?->id, 'clinical_treatment_id' => $treatment?->id,
                'draft_key' => $draftKey,
            ]);
            $this->access->audit($professional, 'record_created', $chart, $record->id);
            if ($record->finalized_at) {
                $this->access->audit($professional, 'record_finalized', $chart, $record->id);
            }

            return [$chart, $record];
        }, 3);

        return $this->saved($request, $chart, $record);
    }

    public function changeTreatment(Request $request, ClinicalChart $clinicalChart, ClinicalTreatment $treatment)
    {
        $professional = $this->professional();
        $chart = $this->access->charts($professional)->findOrFail($clinicalChart->id);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(ClinicalTreatment::STATUSES))],
            'closure_reason' => 'required_if:status,finished,cancelled|nullable|string|max:2500',
        ]);

        DB::transaction(function () use ($chart, $treatment, $professional, $data): void {
            $current = $chart->treatments()->where('professional_id', $professional->id)->lockForUpdate()->findOrFail($treatment->id);
            abort_if(in_array($current->status, ['finished', 'cancelled'], true), 409);
            $closed = in_array($data['status'], ['finished', 'cancelled'], true);
            $current->update([
                'status' => $data['status'],
                'closed_on' => $closed ? now(app('activeBusiness')->timezone)->toDateString() : null,
                'closure_reason' => $closed ? $data['closure_reason'] : null,
            ]);
            $this->access->audit($professional, 'treatment_status_changed', $chart, context: ['treatment_id' => $current->id, 'status' => $current->status]);
        });

        return redirect()->route('clinical-records.show', $chart)->with('status', 'Tratamiento actualizado.');
    }

    public function edit(ClinicalChart $clinicalChart, ClinicalRecord $clinicalRecord)
    {
        $professional = $this->professional();
        $chart = $this->access->charts($professional)->findOrFail($clinicalChart->id);
        $record = $this->ownRecord($chart, $professional, $clinicalRecord->id);
        $this->access->audit($professional, 'draft_viewed', $chart, $record->id);

        return $this->form($professional, $chart, $chart->client, $record->appointment, $record);
    }

    public function update(Request $request, Client $cliente, ClinicalRecord $clinicalRecord)
    {
        abort_unless($cliente->business_id === app('activeBusiness')->id && $clinicalRecord->client_id === $cliente->id, 404);
        $chart = ClinicalChart::findOrFail($clinicalRecord->clinical_chart_id);

        return $this->saveDraft($request, $chart, $clinicalRecord);
    }

    public function saveDraft(Request $request, ClinicalChart $clinicalChart, ClinicalRecord $clinicalRecord)
    {
        $professional = $this->professional();
        $chart = $this->access->charts($professional)->findOrFail($clinicalChart->id);
        $payload = $this->payload($request);

        $revision = $request->validate(['draft_revision' => 'nullable|integer|min:0'])['draft_revision'] ?? null;
        $record = DB::transaction(function () use ($chart, $professional, $clinicalRecord, $payload, $request, $revision) {
            $record = $this->ownRecord($chart, $professional, $clinicalRecord->id, lock: true);
            if (($revision !== null && (int) $revision !== $record->draft_revision)
                || ($revision === null && $record->draft_revision > 0)) {
                abort(409, 'El borrador cambió. Vuelve a abrirlo desde Historia Clínica antes de guardar.');
            }
            $payload['kind'] = $record->kind ?? $payload['kind'];
            $payload['template_answers'] = $this->forms->answers($record->template_schema ?? [], $request->input('answers') ?? [], $payload['status'] === 'final');
            $payload['draft_revision'] = $record->draft_revision + 1;
            $record->update($payload);
            $this->access->audit($professional, $record->finalized_at ? 'record_finalized' : 'draft_updated', $chart, $record->id);

            return $record;
        });

        return $this->saved($request, $chart, $record);
    }

    public function addendum(Request $request, ClinicalChart $clinicalChart, ClinicalRecord $clinicalRecord)
    {
        $professional = $this->professional();
        $chart = $this->access->charts($professional)->findOrFail($clinicalChart->id);
        $original = $chart->records()->where('business_id', $professional->business_id)->where('status', 'final')
            ->whereNull('original_record_id')->findOrFail($clinicalRecord->id);
        $content = $request->validate(['evolution' => 'required|string|max:5000'])['evolution'];

        DB::transaction(function () use ($chart, $original, $professional, $content): void {
            $record = $chart->records()->create([
                'business_id' => $chart->business_id, 'client_id' => $chart->client_id,
                'clinical_treatment_id' => $original->clinical_treatment_id, 'original_record_id' => $original->id,
                'author_id' => $professional->user_id, 'professional_id' => $professional->id,
                'record_date' => now(app('activeBusiness')->timezone)->toDateString(), 'finalized_at' => now('UTC'),
                'status' => 'final', 'kind' => 'addendum', 'evolution' => $content,
            ]);
            $this->access->audit($professional, 'addendum_created', $chart, $record->id);
        });

        return redirect()->route('clinical-records.show', $chart)->with('status', 'Adenda incorporada.');
    }

    private function professional(bool $read = false, bool $hideUnavailable = false): Professional
    {
        $business = app('activeBusiness');
        abort_unless($read || ModuleAvailability::clinicalHistory($business), 404);
        $professional = $this->access->professional($business, request()->user());
        abort_if($hideUnavailable && ! $professional && ! ModuleAvailability::clinicalHistory($business), 404);
        abort_unless($professional, 403);

        return $professional;
    }

    private function writable(): bool
    {
        return ModuleAvailability::clinicalHistory(app('activeBusiness')) && app('activeSubscription')->hasOperationalAccess();
    }

    private function searchClients($query, string $search)
    {
        return $query->where(fn ($query) => $query->where('name', 'like', "%{$search}%")
            ->orWhere('document_number', 'like', "%{$search}%")
            ->orWhere('phone', 'like', "%{$search}%")
            ->orWhere('email', 'like', "%{$search}%"));
    }

    private function appointment(Request $request, Professional $professional, Client $patient): ?Appointment
    {
        if (! $request->filled('appointment_id')) {
            return null;
        }

        return app('activeBusiness')->appointments()->where('professional_id', $professional->id)
            ->where('client_id', $patient->id)->where('status', '!=', Appointment::STATUS_CANCELLED)
            ->findOrFail($request->integer('appointment_id'));
    }

    private function payload(Request $request): array
    {
        // A keyboard submission may arrive without the submit button's value.
        $request->mergeIfMissing(['status' => ClinicalRecord::STATUS_DRAFT]);

        $data = $request->validate([
            'record_date' => 'required|date_format:Y-m-d',
            'kind' => ['nullable', Rule::in(array_keys(self::KINDS))],
            'reason_for_visit' => 'nullable|string|max:180',
            'pain_scale' => 'nullable|integer|between:0,10',
            ...array_fill_keys(array_diff(array_keys(self::FIELDS), ['reason_for_visit', 'pain_scale']), 'nullable|string|max:5000'),
            'status' => 'required|in:draft,final',
            'answers' => 'nullable|array',
        ], [
            'status.required' => 'Elige Guardar borrador o Finalizar atención.',
            'status.in' => 'Elige Guardar borrador o Finalizar atención.',
        ]);
        unset($data['answers']);

        return array_replace(array_fill_keys(array_keys(self::FIELDS), null), $data, [
            'kind' => $data['kind'] ?? 'initial',
            'finalized_at' => $data['status'] === 'final' ? now('UTC') : null,
        ]);
    }

    private function ownRecord(ClinicalChart $chart, Professional $professional, int $id, bool $lock = false): ClinicalRecord
    {
        $record = $chart->records()->where('business_id', $professional->business_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        abort_if($record->status === 'final', 409, 'El registro está finalizado. Agrega una adenda para corregirlo.');
        abort_unless($record->author_id === $professional->user_id && $record->professional_id === $professional->id, 403);

        return $record;
    }

    private function form(Professional $professional, ?ClinicalChart $chart, ?Client $patient, ?Appointment $appointment, ?ClinicalRecord $record = null)
    {
        $business = app('activeBusiness');
        $treatments = $chart?->treatments()->where('professional_id', $professional->id)->where('status', 'active')->orderBy('name')->get() ?? collect();

        $kind = $record?->kind ?? old('kind', request('kind', 'initial'));
        $kind = is_string($kind) && isset(self::KINDS[$kind]) ? $kind : 'initial';
        $previousVersion = old('template_version');
        [$schema, $version] = $record
            ? [$record->template_schema ?? [], $record->clinical_template_version_id]
            : $this->template($kind, is_string($previousVersion) ? $previousVersion : null);

        return response()->view('clinical-records.form', compact('business', 'professional', 'chart', 'patient', 'appointment', 'record', 'treatments', 'schema', 'version', 'kind'))
            ->header('Cache-Control', 'no-store');
    }

    private function saved(Request $request, ClinicalChart $chart, ClinicalRecord $record)
    {
        if ($request->expectsJson() && $record->status === ClinicalRecord::STATUS_DRAFT) {
            return response()->json([
                'action' => route('clinical-records.draft.update', [$chart, $record]),
                'edit' => route('clinical-records.edit', [$chart, $record]),
                'revision' => $record->draft_revision ?? 0,
                'chart' => $chart->identifier(),
            ])->header('Cache-Control', 'no-store');
        }
        if ($request->input('status') === 'final' && $request->boolean('schedule_next') && $chart->client && ! $chart->client->trashed()) {
            return redirect()->route('agenda.create', ['client_id' => $chart->client_id])->with('status', 'Atención finalizada.');
        }

        $message = $request->input('status') === ClinicalRecord::STATUS_FINAL
            ? 'Atención finalizada.'
            : 'Borrador guardado.';

        return redirect()->route('clinical-records.show', $chart)->with('status', $message);
    }

    public function templates(Request $request)
    {
        $this->professional();
        abort_unless($this->managesTemplates(), 403);
        $kind = $request->validate(['kind' => ['sometimes', Rule::in(array_keys(self::KINDS))]])['kind'] ?? 'initial';
        [$schema, $version] = $this->template($kind);

        return view('clinical-records.templates', ['business' => app('activeBusiness'), 'kind' => $kind,
            'kinds' => self::KINDS, 'schema' => $schema, 'version' => $version]);
    }

    public function publishTemplate(Request $request)
    {
        $professional = $this->professional();
        abort_unless($this->managesTemplates(), 403);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
            'fields' => 'required|array|min:1|max:40',
            'fields.*.label' => 'required|string|max:100',
            'fields.*.type' => 'required|in:text,number,yes_no',
            'fields.*.required' => 'sometimes|boolean',
        ]);
        $schema = [];
        foreach (array_values($data['fields']) as $index => $field) {
            $schema[] = [
                'key' => 'field_'.($index + 1), 'label' => $field['label'],
                'type' => $field['type'], 'required' => (bool) ($field['required'] ?? false),
            ];
        }

        DB::transaction(function () use ($professional, $data, $schema): void {
            $business = app('activeBusiness');
            $business->newQuery()->whereKey($business->id)->lockForUpdate()->firstOrFail();
            $version = DB::table('clinical_template_versions')->where('business_id', $business->id)->where('kind', $data['kind'])
                ->orderByDesc('version')->lockForUpdate()->value('version') + 1;
            $id = DB::table('clinical_template_versions')->insertGetId([
                'business_id' => $business->id, 'created_by' => $professional->user_id, 'kind' => $data['kind'],
                'version' => $version, 'schema' => json_encode($schema, JSON_THROW_ON_ERROR), 'published_at' => now('UTC'),
            ]);
            $this->access->audit($professional, 'template_published', context: ['version_id' => $id]);
        }, 3);

        return redirect()->route('clinical-records.templates', ['kind' => $data['kind']])->with('status', 'Versión publicada.');
    }

    private function managesTemplates(): bool
    {
        return in_array(app('activeBusiness')->pivot?->role, ['owner', 'admin'], true);
    }

    private function template(string $kind, ?string $token = null): array
    {
        $business = app('activeBusiness');
        $versions = DB::table('clinical_template_versions')->where('business_id', $business->id)->where('kind', $kind);
        if ($token !== null) {
            try {
                [$tenant, $formKind, $id] = explode(':', Crypt::decryptString($token));
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                abort(422, 'Vuelve a abrir el formulario clínico.');
            }
            abort_unless((int) $tenant === $business->id && $formKind === $kind, 422);
            $version = (int) $id === 0 ? null : $versions->where('id', $id)->first();
            abort_if((int) $id > 0 && ! $version, 404);
        } else {
            $version = $versions->orderByDesc('version')->first();
        }
        if ($version) {
            return [json_decode($version->schema, true, flags: JSON_THROW_ON_ERROR), $version->id];
        }

        $physio = str($business->industry)->lower()->ascii()->contains(['fisioterap', 'rehabilit']);

        return [$physio ? $this->forms->official($kind) : [], null];
    }
}
