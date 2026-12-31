<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Votantes\UpdateVotante;
use App\Http\Controllers\Concerns\ScopesTerritory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Eventos\AttendeeInput;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Lider;
use App\Models\Person;
use App\Models\PersonContactPoint;
use App\Models\WhatsAppSend;
use App\Models\WhatsAppSendRecipient;
use App\Models\WhatsAppTemplate;
use App\Services\Configuracion\Ajuste;
use App\Support\CurrentCampaign;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;

class WhatsAppController extends Controller
{
    use ScopesTerritory;

    // The screen's template filters over the lideres, in SQL: field => expression of the contact value it shows.
    private const CONTACT_FILTER_SQL = [
        'provincia' => 'l.provincia',
        'municipio' => 'COALESCE(g.canonical_name, l.municipio)',
        'tipo' => 'l.tipo',
        'cargo' => 'l.cargo',
        'partido' => 'l.partido',
        'profesion' => 'l.profesion',
        'barrio' => 'l.barrio',
        'estado' => "CASE WHEN l.is_active THEN 'Activo' ELSE 'Inactivo' END",
    ];

    // Longest a birthday send may hold its lock (n8n answers within Http's 30 s timeout).
    private const BIRTHDAY_LOCK_SECONDS = 120;

    // Rows a history listing returns at most (the totals still count them all).
    private const HISTORY_LIST_LIMIT = 5000;

    // Highest minimum of referidos accepted (prepare validates the same cap).
    private const MAX_MIN_REFERIDOS = 50000;

    // Values offered per filter of the screen.
    private const FILTER_OPTIONS_LIMIT = 500;

    // Recipients of one manual send: more is refused with a message to filter (n8n receives them in one payload).
    // Ajuste whatsapp.max_destinatarios (default: N8N_WHATSAPP_MAX_RECIPIENTS).
    public static function maxRecipients(): int
    {
        return Ajuste::int('whatsapp.max_destinatarios');
    }

    /**
     * Lista de contactos para la interfaz de WhatsApp.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        // The source selector is temporarily disabled; always include both contact sources.
        $source = 'todos';

        $templateId = $request->input('template_id');
        $selectedTemplate = $templateId
            ? $this->ownTemplates()
                ->where('is_active', true)
                ->find($templateId)
            : null;

        $persons = collect();

        if (in_array($source, ['todos', 'votantes'], true) && $this->includesPersons()) {
            $query = Person::query()
                ->whereNull('persons.merged_into_id');

            if ($user?->hasTerritoryScopeRestriction()) {
                $allowedGeoIds = $user->allowedGeoIds();

                if (!empty($allowedGeoIds)) {
                    $query->whereHas(
                        'candidacies.contest',
                        fn ($q) => $q->whereIn(
                            'geographic_unit_id',
                            $allowedGeoIds
                        )
                    );
                }
            }

            if ($search = trim((string) $request->input('search'))) {
                $query->where(function ($q) use ($search) {
                    $q->where('persons.full_name', 'ilike', "%{$search}%")
                        ->orWhereHas('contactPoints', function ($cq) use ($search) {
                            $cq->where('type', 'mobile')
                                ->where('is_current', true)
                                ->where(function ($pq) use ($search) {
                                    $pq->where(
                                        'value_normalized',
                                        'ilike',
                                        "%{$search}%"
                                    )->orWhere(
                                        'value_raw',
                                        'ilike',
                                        "%{$search}%"
                                    );
                                });
                        });
                });
            }

            if ($selectedTemplate?->meta_name === 'oscarfc') {
                $birthMonth = $request->integer('birth_month');
                $birthDay = $request->integer('birth_day');

                if ($birthMonth >= 1 && $birthMonth <= 12) {
                    $query->whereMonth('birth_date', $birthMonth);
                }

                if ($birthDay >= 1 && $birthDay <= 31) {
                    $query->whereDay('birth_date', $birthDay);
                }
            }

            $persons = $query
                ->with([
                    'contactPoints' => function ($q) {
                        $q->select([
                            'id',
                            'person_id',
                            'type',
                            'value_raw',
                            'value_normalized',
                            'is_current',
                            'allow_export',
                        ])
                        ->where('type', 'mobile')
                        ->where('is_current', true)
                        ->where(function ($pq) {
                            $pq->where(function ($a) {
                                $a->whereNotNull('value_normalized')
                                    ->where('value_normalized', '!=', '');
                            })->orWhere(function ($a) {
                                $a->whereNotNull('value_raw')
                                    ->where('value_raw', '!=', '');
                            });
                        });
                    },
                    'candidacies.electoralList.organization',
                    'candidacies.contest.office',
                    'candidacies.contest.corporation',
                    'candidacies.contest.geographicUnit',
                ])
                ->select([
                    'persons.id',
                    'persons.full_name',
                    'persons.birth_date',
                    'persons.identity_status',
                ])
                ->get()
                ->map(function (Person $person) {
                    $contact = $person->contactPoints->first();

                    $candidacy = $person->candidacies
                        ->sortByDesc(
                            fn ($c) => $c->outcome_date?->timestamp ?? 0
                        )
                        ->first();

                    $contest = $candidacy?->contest;
                    $organization = $candidacy?->electoralList?->organization;

                    return [
                        'id' => $person->id,
                        'name' => $person->full_name,
                        'phone' => $contact?->value_normalized
                            ?: $contact?->value_raw,
                        'birth_date' => $this->dateValue($person->birth_date),
                        'municipio' => $contest?->geographicUnit?->canonical_name,
                        'partido' => $organization?->canonical_name,
                        'cargo' => $contest?->office?->name
                            ?? $contest?->corporation?->name,
                        'tipo_registro' => $candidacy ? 'Candidato' : 'Persona',
                        'tipo' => $candidacy ? 'Candidato' : 'Persona',
                        'estado' => $person->identity_status,
                        'provincia' => null,
                        'profesion' => null,
                        'barrio' => null,
                        'source' => 'votante',
                    ];
                });
        }

        $lideres = in_array($source, ['todos', 'lideres'], true)
            ? $this->lideresContacts($user, $selectedTemplate, $request->all())
            : null;

        $filterOptions = $this->filterOptions($persons, $lideres);

        /*
        * Solo aplicar filtros configurados en la plantilla seleccionada.
        * Los filtros se reciben como filter_provincia, filter_municipio, etc.
        */
        $persons = $this->personsExcludedByReferidos($selectedTemplate, $request->all())
            ? collect()
            : $this->filterContacts($persons, $selectedTemplate, $request->all());
        if ($lideres) {
            $this->applyContactFilters($lideres, $selectedTemplate, $request->all(), $user);
        }

        // The page comes from SQL: a campaign has tens of thousands of lideres. The electoral persons (only for the
        // platform) are few: they merge by name with the lideres up to this page.
        $perPage = 10;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $lideresTotal = $lideres ? (clone $lideres)->count() : 0;
        $lideresByName = fn () => (clone $lideres)
            ->orderByRaw($this->contactNameOrderExpression('l.nombre'))
            ->orderBy('l.id');

        if ($persons->isEmpty()) {
            $currentItems = $lideres
                ? $this->contactRows($lideresByName()->offset(($currentPage - 1) * $perPage)->limit($perPage)->get())
                : collect();
        } else {
            $firstLideres = $lideres
                ? $this->contactRows($lideresByName()->limit($currentPage * $perPage)->get())
                : collect();
            $currentItems = $persons
                ->concat($firstLideres)
                ->sort(fn ($a, $b) => $this->compareContactOrder($a, $b))
                ->values()
                ->slice(($currentPage - 1) * $perPage, $perPage)
                ->values();
        }

        $paginatedContacts = new LengthAwarePaginator(
            $currentItems,
            $persons->count() + $lideresTotal,
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        $leaderPhoneExpression = $this->leaderPhoneExpression();
        $personRows = null;
        $personPhones = collect();

        foreach ($persons as $person) {
            $phone = $person['phone'];

            if ($phone === null || $phone === '') {
                continue;
            }

            $personPhones->push($phone);
            $personRow = DB::query()
                ->selectRaw(
                    'CAST(? AS uuid) AS id, CAST(? AS text) AS name, CAST(? AS text) AS phone',
                    [$person['id'], $person['name'], $phone]
                );
            $personRows = $personRows
                ? $personRows->unionAll($personRow)
                : $personRow;
        }

        $personPhones = $personPhones->uniqueStrict()->values();
        $leaderRows = $lideres
            ? (clone $lideres)
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select'])
                ->selectRaw('l.id')
                ->selectRaw('l.nombre AS name')
                ->selectRaw("{$leaderPhoneExpression} AS phone")
                ->whereRaw("{$leaderPhoneExpression} IS NOT NULL")
                ->whereRaw("{$leaderPhoneExpression} <> ''")
            : null;
        $allContactRows = $leaderRows;

        if ($personRows) {
            $allContactRows = $allContactRows
                ? $allContactRows->unionAll($personRows)
                : $personRows;
        }

        $selectableTotal = $allContactRows
            ? (int) DB::query()
                ->fromSub($allContactRows, 'all_contacts')
                ->selectRaw('COUNT(DISTINCT phone) AS aggregate')
                ->value('aggregate')
            : 0;

        $currentLeaderRows = collect($currentItems)
            ->filter(fn ($contact) => $contact['source'] === 'lider');
        $leaderPhoneValues = $currentLeaderRows
            ->pluck('phone')
            ->merge($personPhones)
            ->filter(fn ($phone) => $phone !== null && $phone !== '')
            ->uniqueStrict()
            ->values();
        $currentContactIds = collect($currentItems)
            ->map(fn ($contact) => (string) $contact['id'])
            ->values();
        $duplicateContactIds = [];

        if ($allContactRows && $leaderPhoneValues->isNotEmpty()) {
            $rankedLeaderRows = DB::query()
                ->fromSub($allContactRows, 'all_contacts')
                ->select(['id', 'name', 'phone'])
                ->selectRaw(
                    'ROW_NUMBER() OVER (PARTITION BY phone ORDER BY '
                    .$this->contactNameOrderExpression('name')
                    .', id) AS phone_rank'
                )
                ->whereIn('phone', $leaderPhoneValues->all());

            foreach (DB::query()
                ->fromSub($rankedLeaderRows, 'ranked_contacts')
                ->where('phone_rank', '>', 1)
                ->whereIn('id', $currentContactIds->all())
                ->get() as $rankedLeader
            ) {
                $duplicateContactIds[] = (string) $rankedLeader->id;
            }
        }

        $duplicateContactIds = array_values(array_unique($duplicateContactIds));

        $templates = $this->ownTemplates()
            ->where('is_active', true)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'meta_name',
                'body_text',
                'variables',
                'filters',
                'header_type',
                'header_text',
                'language',
                'category',
                'description',
            ]);

        return Inertia::render('Admin/WhatsApp', [
            'can_view_analytics' => app(CurrentCampaign::class)->seesWhatsAppAnalytics(),
            'contacts' => $paginatedContacts,
            'selectable_total' => $selectableTotal,
            'duplicate_contact_ids' => $duplicateContactIds,
            'templates' => $templates,
            'filter_options' => $filterOptions,
            'filters' => [
                'search' => $request->input('search'),
                'birth_month' => $request->input('birth_month'),
                'birth_day' => $request->input('birth_day'),
                'source' => $source,
                'template_id' => $templateId,

                'filter_provincia' => $request->input('filter_provincia', ''),
                'filter_municipio' => $request->input('filter_municipio', ''),
                'filter_tipo' => $request->input('filter_tipo', ''),
                'filter_cargo' => $request->input('filter_cargo', ''),
                'filter_partido' => $request->input('filter_partido', ''),
                'filter_profesion' => $request->input('filter_profesion', ''),
                'filter_barrio' => $request->input('filter_barrio', ''),
                'filter_estado' => $request->input('filter_estado', ''),
                'filter_cumpleanos' => $request->input('filter_cumpleanos', ''),
                'filter_referidos' => $request->input('filter_referidos', ''),
            ],
        ]);
    }

    /**
     * Prepara un envío manual.
     *
     * Para oscarfc, registra los destinatarios seleccionados como
     * campaña de cumpleaños. No envía texto ni imagen desde Laravel.
     * Las demás plantillas conservan el envío al webhook actual.
     */
    public function prepare(Request $request)
    {
        $selectAllMatching = $request->boolean('select_all_matching');
        // The birthday filter comes from a date input («2026-12-01»): «01» is a valid day, the integer rule rejects the zero.
        foreach (['birth_month', 'birth_day'] as $key) {
            $value = $request->input($key);
            if (is_string($value) && preg_match('/^0+\d$/', $value)) {
                $request->merge([$key => ltrim($value, '0')]);
            }
        }

        $this->normalizeFilterInput($request);

        $validated = $request->validate([
            'template_id' => [
                'required',
                'integer',
                'exists:whatsapp_templates,id',
            ],
            'contact_ids' => [
                $selectAllMatching ? 'nullable' : 'required',
                'array',
                $selectAllMatching ? 'min:0' : 'min:1',
                'max:50000',
            ],
            'contact_ids.*' => ['uuid'],
            'select_all_matching' => ['nullable', 'boolean'],
            'confirmar_repetido' => ['nullable', 'boolean'],
            'variables' => ['nullable', 'array'],
            'image_url' => ['nullable', 'url'],
            'image' => ['nullable', 'image', 'max:10240'],
            'source' => ['nullable', 'in:todos,votantes,lideres'],
            'search' => ['nullable', 'string', 'max:255'],
            'birth_month' => ['nullable', 'integer', 'between:1,12'],
            'birth_day' => ['nullable', 'integer', 'between:1,31'],
            'filter_provincia' => ['nullable', 'array', 'max:500'],
            'filter_provincia.*' => ['string', 'max:255'],
            'filter_municipio' => ['nullable', 'array', 'max:500'],
            'filter_municipio.*' => ['string', 'max:255'],
            'filter_tipo' => ['nullable', 'array', 'max:500'],
            'filter_tipo.*' => ['string', 'max:255'],
            'filter_cargo' => ['nullable', 'array', 'max:500'],
            'filter_cargo.*' => ['string', 'max:255'],
            'filter_partido' => ['nullable', 'array', 'max:500'],
            'filter_partido.*' => ['string', 'max:255'],
            'filter_profesion' => ['nullable', 'array', 'max:500'],
            'filter_profesion.*' => ['string', 'max:255'],
            'filter_barrio' => ['nullable', 'array', 'max:500'],
            'filter_barrio.*' => ['string', 'max:255'],
            'filter_estado' => ['nullable', 'array', 'max:500'],
            'filter_estado.*' => ['string', 'max:255'],
            'filter_cumpleanos' => ['nullable', 'date_format:Y-m-d'],
            'filter_referidos' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MIN_REFERIDOS],

            'excluded_contact_ids' => [
                'nullable',
                'array',
                'max:50000',
            ],
            'excluded_contact_ids.*' => ['uuid'],
        ]);
        $template = $this->ownTemplates()
            ->where('is_active', true)
            ->findOrFail($validated['template_id']);

        $source = $validated['source'] ?? 'todos';
        $user = $request->user();
        $configuredFilters = $template->filters ?? [];

        $persons = collect();

        if (
            in_array($source, ['todos', 'votantes'], true)
            && $this->includesPersons()
            && ! $this->personsExcludedByReferidos($template, $validated)
        ) {
            $query = Person::query()
                ->whereNull('persons.merged_into_id')
                ->whereHas('contactPoints', function ($q) {
                    $q->where('type', 'mobile')
                        ->where('is_current', true)
                        ->where(function ($pq) {
                            $pq->where(function ($a) {
                                $a->whereNotNull('value_normalized')
                                    ->where('value_normalized', '!=', '');
                            })->orWhere(function ($a) {
                                $a->whereNotNull('value_raw')
                                    ->where('value_raw', '!=', '');
                            });
                        });
                });

            if (!$selectAllMatching) {
                $query->whereIn('persons.id', $validated['contact_ids'] ?? []);
            }

            if ($selectAllMatching && ($search = trim((string) ($validated['search'] ?? '')))) {
                $query->where(function ($q) use ($search) {
                    $q->where('persons.full_name', 'ilike', "%{$search}%")
                        ->orWhereHas('contactPoints', function ($cq) use ($search) {
                            $cq->where('type', 'mobile')
                                ->where('is_current', true)
                                ->where(function ($pq) use ($search) {
                                    $pq->where('value_normalized', 'ilike', "%{$search}%")
                                        ->orWhere('value_raw', 'ilike', "%{$search}%");
                                });
                        });
                });
            }

            if ($selectAllMatching && $template->meta_name === 'oscarfc') {
                if (!empty($validated['birth_month'])) {
                    $query->whereMonth('birth_date', $validated['birth_month']);
                }

                if (!empty($validated['birth_day'])) {
                    $query->whereDay('birth_date', $validated['birth_day']);
                }
            }

            if (
                $selectAllMatching
                && $template->meta_name !== 'oscarfc'
                && in_array('cumpleanos', $configuredFilters, true)
                && !empty($validated['filter_cumpleanos'])
            ) {
                $birthday = Carbon::createFromFormat(
                    '!Y-m-d',
                    $validated['filter_cumpleanos']
                );

                $query->whereMonth('birth_date', $birthday->month)
                    ->whereDay('birth_date', $birthday->day);
            }

            if ($user?->hasTerritoryScopeRestriction()) {
                $allowedGeoIds = $user->allowedGeoIds();

                if (!empty($allowedGeoIds)) {
                    $query->whereHas(
                        'candidacies.contest',
                        fn ($q) => $q->whereIn(
                            'geographic_unit_id',
                            $allowedGeoIds
                        )
                    );
                }
            }

            $persons = $query
                ->with([
                    'contactPoints' => function ($q) {
                        $q->where('type', 'mobile')
                            ->where('is_current', true)
                            ->where(function ($pq) {
                                $pq->where(function ($a) {
                                    $a->whereNotNull('value_normalized')
                                        ->where('value_normalized', '!=', '');
                                })->orWhere(function ($a) {
                                    $a->whereNotNull('value_raw')
                                        ->where('value_raw', '!=', '');
                                });
                            });
                    },
                    'candidacies.electoralList.organization',
                    'candidacies.contest.office',
                    'candidacies.contest.corporation',
                    'candidacies.contest.geographicUnit',
                ])
                ->get()
                ->map(function (Person $person) {
                    $contact = $person->contactPoints->first();

                    $candidacy = $person->candidacies
                        ->sortByDesc(
                            fn ($c) => $c->outcome_date?->timestamp ?? 0
                        )
                        ->first();

                    $contest = $candidacy?->contest;

                    return [
                        'id' => $person->id,
                        'name' => $person->full_name,
                        'phone' => $contact?->value_normalized
                            ?: $contact?->value_raw,
                        'municipio' => $contest?->geographicUnit?->canonical_name,
                        'partido' => $candidacy?->electoralList?->organization?->canonical_name,
                        'cargo' => $contest?->office?->name
                            ?? $contest?->corporation?->name,
                        'tipo' => $candidacy ? 'Candidato' : 'Persona',
                        'estado' => $person->identity_status,
                        'provincia' => null,
                        'profesion' => null,
                        'barrio' => null,
                        'source' => 'votante',
                    ];
                });
        }

        $lideres = collect();

        if (in_array($source, ['todos', 'lideres'], true)) {
            $query = $this->lideresContacts($user, $template, $selectAllMatching ? $validated : [])
                ->where(function ($q) {
                    $q->where(function ($a) {
                        $a->whereNotNull('l.telefono')
                            ->where('l.telefono', '!=', '');
                    })->orWhereExists(function ($cq) {
                        $cq->select(DB::raw(1))
                            ->from('lider_contactos as cp')
                            ->whereColumn('cp.lider_id', 'l.id')
                            ->where(fn ($active) => $this->contactoActivo($active, 'cp.estado'))
                            ->whereNotNull('cp.valor')
                            ->where('cp.valor', '!=', '');
                    });
                });

            if (!$selectAllMatching) {
                $query->whereIn('l.id', $validated['contact_ids'] ?? []);

                if (
                    in_array('referidos', $template->filters ?? [], true)
                    && isset($validated['filter_referidos'])
                ) {
                    $this->applyContactFilters($query, $template, [
                        'filter_referidos' => $validated['filter_referidos'],
                    ], $user);
                }
            } else {
                $this->applyContactFilters($query, $template, $validated, $user);

                // Counted BEFORE reading: «select all» over a whole city must not load tens of thousands of fichas. It counts
                // phones (a number shared by two fichas is one recipient, as the dedupe below keeps one), and the ones
                // unchecked by hand do not count. The unchecked fichas still go through the dedupe below (so the winner of a
                // duplicate is the same one the screen showed) and are dropped after it: unchecking the winner of a
                // duplicate therefore leaves that phone out altogether, the other ficha does not take its place.
                $phones = $this->distinctLeaderPhones($query, $validated['excluded_contact_ids'] ?? []);
                if ($phones > self::maxRecipients()) {
                    return response()->json([
                        'message' => 'Son '.number_format($phones, 0, ',', '.').' destinatarios y el máximo por envío es '
                            .number_format(self::maxRecipients(), 0, ',', '.').'. Usa los filtros para dividir el envío.',
                    ], 422);
                }
            }

            $lideres = $this->contactRows($query->orderBy('l.id')->get());
        }

        $recipients = $persons
            ->concat($lideres)
            ->filter(fn ($recipient) => !empty($recipient['phone']))
            ->values();

        /*
        * Aplicar filtros de plantilla únicamente cuando se seleccionan
        * todos los destinatarios que coinciden con los criterios.
        */
        if ($selectAllMatching) {
            foreach ([
                'provincia',
                'municipio',
                'tipo',
                'cargo',
                'partido',
                'profesion',
                'barrio',
                'estado',
            ] as $field) {
                $rawValue = $validated["filter_{$field}"] ?? [];

                $values = is_array($rawValue)
                    ? $rawValue
                    : [$rawValue];

                $values = array_values(array_filter(
                    array_map(
                        static fn ($value) => trim((string) $value),
                        $values
                    ),
                    static fn ($value) => $value !== ''
                ));

                if (
                    count($values) > 0
                    && in_array($field, $configuredFilters, true)
                ) {
                    $recipients = $recipients->filter(
                        function ($recipient) use ($field, $values) {
                            $contactValue = mb_strtolower(
                                (string) ($recipient[$field] ?? '')
                            );

                            if ($contactValue === '') {
                                return false;
                            }

                            foreach ($values as $value) {
                                if (
                                    str_contains(
                                        $contactValue,
                                        mb_strtolower($value)
                                    )
                                ) {
                                    return true;
                                }
                            }

                            return false;
                        }
                    );
                }
            }
        }

        $dedupeRecipientIds = $recipients
            ->sort(fn ($a, $b) => $this->compareContactOrder($a, $b))
            ->unique(fn ($recipient) => $recipient['phone'], true)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->flip();

        $recipients = $recipients
            ->filter(fn ($recipient) => $dedupeRecipientIds->has(
                (string) $recipient['id']
            ))
            ->values();

        if (!$selectAllMatching) {
            $selectedIds = collect($validated['contact_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->flip();

            $recipients = $recipients
                ->filter(fn ($recipient) => $selectedIds->has(
                    (string) $recipient['id']
                ))
                ->values();
        } else {
            $excludedIds = collect($validated['excluded_contact_ids'] ?? [])
                ->map(fn ($id) => (string) $id)
                ->flip();

            if ($excludedIds->isNotEmpty()) {
                $recipients = $recipients
                    ->reject(
                        fn ($recipient) => $excludedIds->has(
                            (string) $recipient['id']
                        )
                    )
                    ->values();
            }
        }


        if ($recipients->isEmpty()) {
            return response()->json([
                'message' => 'No se encontraron destinatarios válidos para el envío.',
            ], 422);
        }

        if ($recipients->count() > self::maxRecipients()) {
            return response()->json([
                'message' => 'Son '.number_format($recipients->count(), 0, ',', '.').' destinatarios y el máximo por envío es '
                    .number_format(self::maxRecipients(), 0, ',', '.').'. Usa los filtros para dividir el envío.',
            ], 422);
        }

        $campaignType = match ($template->meta_name) {
            'oscarfc' => 'birthday',
            'invitacion_evento' => 'event',
            'navidad_jojo' => 'christmas',
            default => null,
        };

        if ($campaignType !== 'birthday') {
            return $this->createAndDispatch($request, $template, $recipients, $campaignType, $validated);
        }

        // One birthday greeting per campaign and day: a second click, or another tab, would message everyone twice.
        // The lock covers the check, the send and the call to n8n, so two requests at once cannot both pass.
        $date = Carbon::now('America/Bogota')->toDateString();
        $lock = Cache::lock('whatsapp-cumpleanos:'.$template->campaign_id.':'.$date, self::BIRTHDAY_LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'en_curso' => true,
                'message' => 'Ya se está preparando el saludo de cumpleaños de hoy. Espera unos segundos y revisa el historial.',
            ], 409);
        }

        try {
            $previous = $request->boolean('confirmar_repetido')
                ? null
                : $this->birthdaySendOf($template->campaign_id, $date);

            if ($previous) {
                // Everyone greeted today, across all of the day's sends; the time is the latest one's.
                $count = (int) $previous->recipients_today;
                $time = $previous->created_at?->copy()->setTimezone('America/Bogota')->format('H:i');

                return response()->json([
                    'success' => false,
                    'duplicado' => true,
                    'message' => 'Ya se envió el saludo de cumpleaños de hoy a '.number_format($count, 0, ',', '.')
                        .' '.($count === 1 ? 'persona' : 'personas').($time ? ' (a las '.$time.')' : '').'. ¿Enviarlo de nuevo?',
                    'enviados' => $count,
                    'hora' => $time,
                ], 409);
            }

            return $this->createAndDispatch($request, $template, $recipients, $campaignType, $validated);
        } finally {
            $lock->release();
        }
    }

    // Today's latest birthday send of the campaign with someone in it (a send of n8n's daily list counts too), with
    // recipients_today = the recipients of all of today's birthday sends of the campaign.
    private function birthdaySendOf(string $campaignId, string $date): ?WhatsAppSend
    {
        $today = fn () => WhatsAppSend::query()
            ->where('campaign_id', $campaignId)
            ->where('campaign_type', 'birthday')
            ->whereDate('campaign_date', $date);

        $latest = $today()->whereHas('recipients')->latest('id')->first();
        $latest?->setAttribute('recipients_today', WhatsAppSendRecipient::query()
            ->whereIn('whatsapp_send_id', $today()->select('id'))->count());

        return $latest;
    }

    // Saves the send with its recipients and hands it to n8n; a failure deletes it again.
    private function createAndDispatch(
        Request $request,
        WhatsAppTemplate $template,
        Collection $recipients,
        ?string $campaignType,
        array $validated
    ) {
        $send = DB::transaction(function () use (
            $template,
            $recipients,
            $campaignType
        ) {
            $send = $this->createSend($template, [
                'campaign_type' => $campaignType,
                'campaign_date' => $campaignType !== null
                    ? Carbon::now('America/Bogota')->toDateString()
                    : null,
            ]);

            $now = now();
            foreach ($recipients->chunk(500) as $chunk) {
                WhatsAppSendRecipient::insert($chunk->map(fn ($recipient) => [
                    'whatsapp_send_id' => $send->id,
                    'person_id' => $recipient['id'],
                    'name' => $recipient['name'],
                    'phone' => $recipient['phone'],
                    'status' => 'pendiente',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all());
            }

            return $send;
        });

        $savedRecipients = $send->recipients()
            ->get(['id', 'whatsapp_send_id', 'person_id', 'name', 'phone', 'status'])
            ->map(fn (WhatsAppSendRecipient $recipient) => [
                'id' => $recipient->person_id,
                'send_recipient_id' => $recipient->id,
                'send_id' => $recipient->whatsapp_send_id,
                'name' => $recipient->name,
                'phone' => $recipient->phone,
                'status' => $recipient->status,
            ])
            ->values();

        /*
        * Se mantiene el payload y el webhook actuales de n8n.
        */
        $payload = [
            'send_id' => $send->id,
            'template' => [
                'id' => $template->id,
                'name' => $template->name,
                'meta_name' => $template->meta_name,
                'language' => $template->language,
                'category' => $template->category,
                'body_text' => $template->body_text,
            ],
            'recipients' => $savedRecipients->all(),
            'variables' => $validated['variables'] ?? [],
            'image_url' => $validated['image_url'] ?? null,
        ];

        $webhook = config('services.n8n.whatsapp_webhook');

        if (!$webhook) {
            $send->delete();

            return response()->json([
                'message' => 'No está configurada la URL del webhook de n8n.',
            ], 500);
        }

        try {
            if ($request->hasFile('image')) {
                $image = $request->file('image');

                $response = Http::attach(
                    'image',
                    file_get_contents($image->getRealPath()),
                    $image->getClientOriginalName()
                )->post($webhook, [
                    'payload' => json_encode(
                        $payload,
                        JSON_UNESCAPED_UNICODE
                    ),
                ]);
            } else {
                $response = Http::post($webhook, $payload);
            }
        } catch (\Throwable $exception) {
            $send->delete();

            report($exception);

            return response()->json([
                'message' => 'No fue posible conectar con n8n.',
            ], 502);
        }

        if ($response->failed()) {
            $send->delete();

            return response()->json([
                'message' => 'No fue posible enviar los datos a n8n.',
                'n8n_response' => $response->body(),
            ], 502);
        }

        return response()->json([
            'message' => 'Envío en progreso, revise el historial',
            'send_id' => $send->id,
            'recipients_count' => $savedRecipients->count(),
        ]);
    }

    /**
     * Endpoint para n8n: devuelve la campaña de cumpleaños del día.
     *
     * Si la interfaz ya registró una selección de cumpleaños para hoy,
     * devuelve esos destinatarios. Si no existe una campaña para hoy,
     * crea una con los contactos que cumplen años hoy y tienen teléfono.
     *
     * Autenticación: X-Birthday-Token o Authorization: Bearer <token>.
     */
    public function birthdayRecipients(Request $request)
    {
        if (!$this->hasValidBirthdayToken($request)) {
            return response()->json([
                'message' => 'No autorizado.',
            ], 401);
        }

        $today = Carbon::now('America/Bogota')->startOfDay();
        $date = $today->toDateString();

        $template = WhatsAppTemplate::query()
            ->where('meta_name', 'oscarfc')
            ->where('is_active', true)
            ->first();

        if (!$template) {
            return response()->json([
                'message' => 'No se encontró la plantilla activa oscarfc.',
            ], 404);
        }

        $send = WhatsAppSend::query()
            ->where('campaign_type', 'birthday')
            ->whereDate('campaign_date', $date)
            ->where('template_id', $template->id)
            ->latest('id')
            ->first();

        if (!$send) {
            $recipients = $this->getTodayBirthdayRecipients($today, $template);

            $send = DB::transaction(function () use (
                $template,
                $date,
                $recipients
            ) {
                $send = $this->createSend($template, [
                    'campaign_type' => 'birthday',
                    'campaign_date' => $date,
                ]);

                foreach ($recipients as $recipient) {
                    WhatsAppSendRecipient::create([
                        'whatsapp_send_id' => $send->id,
                        'person_id' => $recipient['id'],
                        'name' => $recipient['name'],
                        'phone' => $recipient['phone'],
                        'status' => 'pendiente',
                    ]);
                }

                return $send;
            });
        }

        $savedRecipients = $send->recipients()
            ->orderBy('id')
            ->get([
                'id',
                'whatsapp_send_id',
                'person_id',
                'name',
                'phone',
                'status',
            ])
            ->map(fn (WhatsAppSendRecipient $recipient) => [
                'id' => $recipient->person_id,
                'send_recipient_id' => $recipient->id,
                'send_id' => $recipient->whatsapp_send_id,
                'name' => $recipient->name,
                'phone' => $recipient->phone,
                'status' => $recipient->status,
            ])
            ->values();

        return response()->json([
            'send_id' => $send->id,
            'campaign_date' => $date,
            'template' => [
                'id' => $template->id,
                'name' => $template->name,
                'meta_name' => $template->meta_name,
                'language' => $template->language,
                'body_text' => $template->body_text,
            ],
            'recipients_count' => $savedRecipients->count(),
            'recipients' => $savedRecipients,
        ]);
    }

    /**
     * Construye la lista de cumpleaños de hoy para personas y líderes.
     *
     * Solo líderes de la campaña dueña de la plantilla (si tiene WhatsApp); las personas electorales
     * compartidas solo con la plantilla de la campaña de plataforma.
     */
    private function getTodayBirthdayRecipients(Carbon $today, WhatsAppTemplate $template): array
    {
        if (! DB::table('campaigns')->where('id', $template->campaign_id)->value('whatsapp_enabled')) {
            return [];
        }

        $month = (int) $today->month;
        $day = (int) $today->day;

        $persons = $template->campaign_id !== Campaign::DEFAULT_ID ? collect() : Person::query()
            ->whereNull('persons.merged_into_id')
            ->whereNotNull('persons.birth_date')
            ->whereMonth('persons.birth_date', $month)
            ->whereDay('persons.birth_date', $day)
            ->whereHas('contactPoints', function ($q) {
                $q->where('type', 'mobile')
                    ->where('is_current', true)
                    ->where(function ($pq) {
                        $pq->where(function ($a) {
                            $a->whereNotNull('value_normalized')
                                ->where('value_normalized', '!=', '');
                        })->orWhere(function ($a) {
                            $a->whereNotNull('value_raw')
                                ->where('value_raw', '!=', '');
                        });
                    });
            })
            ->with([
                'contactPoints' => function ($q) {
                    $q->where('type', 'mobile')
                        ->where('is_current', true)
                        ->where(function ($pq) {
                            $pq->where(function ($a) {
                                $a->whereNotNull('value_normalized')
                                    ->where('value_normalized', '!=', '');
                            })->orWhere(function ($a) {
                                $a->whereNotNull('value_raw')
                                    ->where('value_raw', '!=', '');
                            });
                        });
                },
            ])
            ->get()
            ->map(function (Person $person) {
                $contact = $person->contactPoints->first();

                return [
                    'id' => $person->id,
                    'name' => $person->full_name,
                    'phone' => $contact?->value_normalized
                        ?: $contact?->value_raw,
                ];
            });

        // Called by n8n without a user, so the campaign scope of Lider does not apply: the template's campaign only.
        $lideres = Lider::query()
            ->where('lideres.campaign_id', $template->campaign_id)
            ->whereIn('lideres.campaign_id', $this->whatsappCampaignIds())
            ->whereNotNull('fecha_nacimiento')
            ->whereMonth('fecha_nacimiento', $month)
            ->whereDay('fecha_nacimiento', $day)
            // Only active adults: inactive fichas include minors and deceased people (Electo import).
            ->where('lideres.is_active', true)
            ->where(fn ($q) => $q->where('lideres.fallecido', false)->orWhereNull('lideres.fallecido'))
            ->whereDate('fecha_nacimiento', '<=', $today->copy()->subYears(18)->toDateString())
            ->where(function ($q) {
                $q->where(function ($a) {
                    $a->whereNotNull('telefono')
                        ->where('telefono', '!=', '');
                })->orWhereHas('contactos', function ($cq) {
                    $cq->where(fn ($active) => $this->contactoActivo($active, 'estado'))
                    ->whereNotNull('valor')
                    ->where('valor', '!=', '');
                });
            })
            ->with([
                'contactos' => function ($q) {
                    $q->where(fn ($cq) => $this->contactoActivo($cq, 'estado'))->orderByDesc('principal');
                },
            ])
            ->get()
            ->map(function (Lider $lider) {
                $phone = $lider->telefono
                    ?: $lider->contactos->first()?->valor;

                return [
                    'id' => $lider->id,
                    'name' => $lider->nombre,
                    'phone' => $phone,
                ];
            });

        return $persons
            ->concat($lideres)
            ->filter(fn ($recipient) => !empty($recipient['phone']))
            ->values()
            ->all();
    }

    /**
     * Actualización de estado usada por la interfaz y los envíos existentes.
     */
    public function updateRecipientStatus(
        Request $request,
        WhatsAppSendRecipient $recipient
    ) {
        if (!$this->hasValidBirthdayToken($request)) {
            return response()->json([
                'message' => 'No autorizado.',
            ], 401);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:pendiente,enviando,enviado,leido,error'],
        ]);

        $recipient->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'success' => true,
            'recipient_id' => $recipient->id,
            'status' => $recipient->status,
        ]);
    }

    /**
     * Actualización de estado protegida para n8n.
     */


    /**
     * Actualiza el estado de un destinatario usando el teléfono recibido desde Meta.
     */


    public function updateRecipientStatusByPhone(Request $request)
    {
        if (!$this->hasValidBirthdayToken($request)) {
            return response()->json([
                'message' => 'No autorizado.',
            ], 401);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'status' => ['required', 'in:sent,delivered,read,failed'],
            'send_id' => ['nullable', 'integer'],
            'error_reason' => ['nullable', 'string', 'max:10000'],
            'error_data' => ['nullable', 'array'],
            'error_data.details' => ['nullable', 'string', 'max:10000'],
            'title' => ['nullable', 'string', 'max:1000'],
            'message' => ['nullable', 'string', 'max:10000'],
        ]);

        $phoneDigits = preg_replace('/\D+/', '', $validated['phone']);

        // Quitar el indicativo colombiano únicamente si tiene 12 dígitos.
        if (strlen($phoneDigits) === 12 && str_starts_with($phoneDigits, '57')) {
            $phoneDigits = substr($phoneDigits, 2);
        }

        if ($phoneDigits === '') {
            return response()->json([
                'success' => false,
                'message' => 'No se recibió un número de teléfono válido.',
            ], 422);
        }

        // Buscar coincidencia exacta del teléfono,
        // quitando el indicativo colombiano 57 cuando corresponda.
        $recipient = WhatsAppSendRecipient::query()
            ->whereHas('send', fn ($q) => $q->whereIn(
                'campaign_id',
                $this->whatsappCampaignIds()
            ))
            ->when(
                $validated['send_id'] ?? null,
                fn ($q, $sendId) => $q->where(
                    'whatsapp_send_id',
                    $sendId
                )
            )
            ->whereIn('status', ['pendiente', 'enviando', 'enviado'])
            ->whereRaw(
                "(
                    CASE
                        WHEN length(regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g')) = 12
                             AND left(regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g'), 2) = '57'
                        THEN substring(regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g') from 3)
                        ELSE regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g')
                    END
                ) = ?",
                [$phoneDigits]
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if (!$recipient) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró un destinatario pendiente para ese teléfono.',
            ], 404);
        }

        // Detectar automáticamente teléfonos incompletos.
        $phoneIsInvalid = strlen($phoneDigits) !== 10;

        if ($phoneIsInvalid) {
            $newStatus = 'error';
            $errorReason = 'Número de teléfono mal escrito o incompleto.';
        } else {
            $newStatus = match ($validated['status']) {
                'sent' => 'enviando',
                'delivered' => 'enviado',
                'read' => 'leido',
                'failed' => 'error',
            };

            $errorReason = null;

            if ($validated['status'] === 'failed') {
                $errorReason = $validated['error_reason']
                    ?? data_get($validated, 'error_data.details')
                    ?? $validated['title']
                    ?? $validated['message']
                    ?? null;

                $errorReason = is_string($errorReason)
                    ? trim($errorReason)
                    : null;

                if ($errorReason === '') {
                    $errorReason = null;
                }
            }
        }

        $recipient->update([
            'status' => $newStatus,
            'error_reason' => $errorReason,
        ]);

        return response()->json([
            'success' => true,
            'recipient_id' => $recipient->id,
            'send_id' => $recipient->whatsapp_send_id,
            'phone' => $recipient->phone,
            'meta_status' => $validated['status'],
            'status' => $recipient->status,
            'error_reason' => $recipient->error_reason,
        ]);
    }

    /**
     * Guarda el mensaje final y la imagen generados por n8n.
     *
     * Cumpleaños:
     * - message_text e image_url se guardan por destinatario.
     *
     * Eventos:
     * - message_text se guarda por destinatario.
     * - image_url se guarda en el envío.
     */

    public function saveRecipientMessageData(Request $request)
    {
        if (!$this->hasValidBirthdayToken($request)) {
            return response()->json([
                'message' => 'No autorizado.',
            ], 401);
        }

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'send_id' => ['required', 'integer', 'min:1'],
            'message_text' => ['required', 'string', 'max:10000'],
            'image_url' => ['required', 'url', 'max:2048'],
        ]);

        // Normalizar el teléfono, conservando los últimos 10 dígitos.
        $phoneDigits = preg_replace('/\D+/', '', $validated['phone']);

        if (strlen($phoneDigits) < 10) {
            return response()->json([
                'success' => false,
                'message' => 'El número de teléfono no es válido.',
            ], 422);
        }

        $lastTenDigits = substr($phoneDigits, -10);

        // Buscar el destinatario dentro del envío indicado.
        $recipient = WhatsAppSendRecipient::query()
            ->where('whatsapp_send_id', $validated['send_id'])
            ->whereHas('send', fn ($q) => $q->whereIn(
                'campaign_id',
                $this->whatsappCampaignIds()
            ))
            ->whereRaw(
                "right(regexp_replace(COALESCE(phone, ''), '[^0-9]', '', 'g'), 10) = ?",
                [$lastTenDigits]
            )
            ->orderByDesc('id')
            ->first();

        if (!$recipient) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el destinatario para ese teléfono y envío.',
            ], 404);
        }

        $send = $recipient->send;

        if (!$send) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el envío del destinatario.',
            ], 404);
        }

        $send->loadMissing('template');

        $metaName = $send->template?->meta_name;

        // Verificar que corresponda a una campaña compatible.
        if (
            !(
                $send->campaign_type === 'birthday'
                && $metaName === 'oscarfc'
            )
            &&
            !(
                $send->campaign_type === 'event'
                && $metaName === 'invitacion_evento'
            )
            &&
            !(
                $send->campaign_type === 'christmas'
                && $metaName === 'navidad_jojo'
            )
        ) {
            return response()->json([
                'success' => false,
                'message' => 'El destinatario no pertenece a una campaña compatible.',
            ], 422);
        }

        // Guardar los datos según el tipo de campaña.
        DB::transaction(function () use (
            $recipient,
            $send,
            $validated
        ) {
            $recipient->update([
                'message_text' => $validated['message_text'],
            ]);

            if ($send->campaign_type === 'birthday') {
                $recipient->update([
                    'image_url' => $validated['image_url'],
                ]);
            } else {
                $send->update([
                    'image_url' => $validated['image_url'],
                ]);
            }
        });

        return response()->json([
            'success' => true,
            'recipient_id' => $recipient->id,
            'send_id' => $send->id,
            'phone' => $recipient->phone,
            'campaign_type' => $send->campaign_type,
            'message_saved' => true,
            'image_saved' => true,
        ]);
    }

    public function updateBirthdayRecipientStatus(
        Request $request,
        WhatsAppSendRecipient $recipient
    ) {
        if (!$this->hasValidBirthdayToken($request)) {
            return response()->json([
                'message' => 'No autorizado.',
            ], 401);
        }

        if ($recipient->send?->campaign_type !== 'birthday') {
            return response()->json([
                'message' => 'El destinatario no pertenece a un envío de cumpleaños.',
            ], 422);
        }

        $validated = $request->validate([
            'status' => ['required', 'in:pendiente,enviando,enviado,leido,error'],
        ]);

        $recipient->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'success' => true,
            'recipient_id' => $recipient->id,
            'status' => $recipient->status,
        ]);
    }

    /**
     * Consulta el estado de un envío para el seguimiento de la interfaz.
     */
    public function status(WhatsAppSend $send)
    {
        abort_unless($send->campaign_id === $this->ownCampaignId(), 404);

        $send->load([
            'recipients:id,whatsapp_send_id,person_id,name,phone,status,error_reason',
        ]);

        return response()->json([
            'send_id' => $send->id,
            'campaign_type' => $send->campaign_type,
            'campaign_date' => $this->dateValue($send->campaign_date),
            'recipients' => $send->recipients,
        ]);
    }

    /**
     * Historial de cumpleaños para una fecha concreta.
     * Ruta web: /admin/whatsapp/birthdays/history?date=YYYY-MM-DD
     */
    public function birthdayHistory(Request $request)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = $validated['date']
            ?? Carbon::now('America/Bogota')->toDateString();

        $birthday = Carbon::createFromFormat('!Y-m-d', $date);
        $birthdayPersonIds = Person::query()
            ->whereNotNull('birth_date')
            ->whereMonth('birth_date', $birthday->month)
            ->whereDay('birth_date', $birthday->day)
            ->pluck('id');
        $birthdayLeaderIds = Lider::query()
            ->where('lideres.campaign_id', $this->ownCampaignId())
            ->whereNotNull('fecha_nacimiento')
            ->whereMonth('fecha_nacimiento', $birthday->month)
            ->whereDay('fecha_nacimiento', $birthday->day)
            ->pluck('id');
        $birthdayRecipientIds = $birthdayPersonIds
            ->merge($birthdayLeaderIds)
            ->unique()
            ->values();

        $sends = WhatsAppSend::query()
            ->with([
                'template:id,name,meta_name',
                'recipients' => function ($query) use ($birthdayRecipientIds) {
                    $query->whereIn('person_id', $birthdayRecipientIds)
                        ->select([
                            'id',
                            'whatsapp_send_id',
                            'person_id',
                            'name',
                            'phone',
                            'status',
                            'error_reason',
                            'message_text',
                            'image_url',
                            'created_at',
                            'updated_at',
                        ]);
                },
            ])
            ->where('campaign_id', $this->ownCampaignId())
            ->where('campaign_type', 'birthday')
            ->whereHas('recipients', function ($query) use ($birthdayRecipientIds) {
                $query->whereIn('person_id', $birthdayRecipientIds);
            })
            ->orderBy('id')
            ->get();

        $recipientIds = $sends
            ->flatMap(fn (WhatsAppSend $send) => $send->recipients->pluck('person_id'))
            ->filter()
            ->unique()
            ->values();

        $personBirthDates = Person::query()
            ->whereIn('id', $recipientIds)
            ->pluck('birth_date', 'id');

        $leaderBirthDates = Lider::query()
            ->where('lideres.campaign_id', $this->ownCampaignId())
            ->whereIn('id', $recipientIds)
            ->pluck('fecha_nacimiento', 'id');
        // person_id has no source discriminator, so do not guess when both tables contain the same ID.
        $ambiguousRecipientIds = $personBirthDates->keys()
            ->intersect($leaderBirthDates->keys())
            ->flip();
        $historySources = $this->historyRecipientSources(
            $sends->flatMap(fn (WhatsAppSend $send) => $send->recipients)
        );

        $recipients = $sends
            ->flatMap(function (WhatsAppSend $send) use (
                $personBirthDates,
                $leaderBirthDates,
                $ambiguousRecipientIds,
                $historySources,
                $birthday
            ) {
                return $send->recipients
                    ->filter(function (WhatsAppSendRecipient $recipient) use (
                        $personBirthDates,
                        $leaderBirthDates,
                        $ambiguousRecipientIds,
                        $birthday
                    ) {
                        $personId = $recipient->person_id;
                        if ($ambiguousRecipientIds->has($personId)) {
                            return false;
                        }

                        $birthDate = $personBirthDates->get($personId)
                            ?? $leaderBirthDates->get($personId);

                        return $birthDate
                            && Carbon::parse($birthDate)->format('m-d') === $birthday->format('m-d');
                    })
                    ->map(function (WhatsAppSendRecipient $recipient) use (
                        $send,
                        $personBirthDates,
                        $leaderBirthDates,
                        $historySources
                    ) {
                        $birthDate = $personBirthDates->get($recipient->person_id)
                            ?? $leaderBirthDates->get($recipient->person_id);
                        $source = $historySources[$recipient->id] ?? [];

                        return [
                            'id' => $recipient->id,
                            'person_id' => $recipient->person_id,
                            'person_source' => $source['person_source'] ?? null,
                            'person_type' => $source['person_type'] ?? null,
                            'send_id' => $send->id,
                            'name' => $recipient->name,
                            'phone' => $recipient->phone,
                            'birth_date' => $this->dateValue($birthDate),
                            'status' => $recipient->status,
                            'error_reason' => $recipient->error_reason,
                            'message_text' => $recipient->message_text,
                            'image_url' => $recipient->image_url,
                            'campaign_date' => $this->dateValue(
                                $send->campaign_date
                            ),
                            'created_at' => $recipient->created_at,
                            'updated_at' => $recipient->updated_at,
                        ];
                    });
            })
            ->values();

        return response()->json([
            'date' => $date,
            'campaigns_count' => $recipients->pluck('send_id')->unique()->count(),
            'recipients_count' => $recipients->count(),
            'summary' => [
                'pendiente' => $recipients->where('status', 'pendiente')->count(),
                'enviando' => $recipients->where('status', 'enviando')->count(),
                'enviado' => $recipients->where('status', 'enviado')->count(),
                'leido' => $recipients->where('status', 'leido')->count(),
                'error' => $recipients->where('status', 'error')->count(),
            ],
            'recipients' => $recipients,
        ]);
    }

    /**
     * Consulta de cumpleaños de las fichas (líderes) de la campaña propia entre dos fechas.
     *
     * Mismos filtros de seguridad que el envío masivo (lideresContacts): campaña propia (nunca subcampañas),
     * territorio del usuario, activas, no fallecidas y mayores de edad el día del cumpleaños. La autorización de
     * datos (autoriza_datos) no se exige porque ni el envío de cumpleaños ni lideresContacts la exigen: esta lista
     * muestra a quién se le saluda, y es la misma que recibiría el mensaje. Las personas electorales (persons)
     * quedan fuera: son datos de la plataforma y no se piden aquí.
     * Todo el filtrado ocurre en SQL (mes-día) y la respuesta tiene un tope de filas.
     */
    public function birthdayRange(Request $request)
    {
        $maxDays = max(1, (int) config('services.n8n.birthday_range_max_days', 92));
        $limit = max(1, (int) config('services.n8n.birthday_range_limit', 5000));

        $validator = Validator::make($request->query(), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'filter_tipo' => ['sometimes', 'array'],
            'filter_tipo.*' => ['string'],
            'filter_cargo' => ['sometimes', 'array'],
            'filter_cargo.*' => ['string'],
            'filter_partido' => ['sometimes', 'array'],
            'filter_partido.*' => ['string'],
        ]);
        $validator->after(function ($validator) use ($maxDays) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->getData();
            $days = (int) Carbon::createFromFormat('!Y-m-d', $data['from'])
                ->diffInDays(Carbon::createFromFormat('!Y-m-d', $data['to'])) + 1;

            if ($days > $maxDays) {
                $validator->errors()->add('to', "El rango no puede pasar de {$maxDays} días.");
            }
        });
        $validated = $validator->validate();

        $from = Carbon::createFromFormat('!Y-m-d', $validated['from']);
        $to = Carbon::createFromFormat('!Y-m-d', $validated['to']);

        // Mes-día => fecha del cumpleaños dentro del rango (como mucho 92). Quien nació un 29 de febrero cumple
        // el 28 en los años no bisiestos.
        $dateOfMonthDay = [];
        $monthDaysByYear = [];
        $feb29AsFeb28 = false;
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $keys = [$day->format('m-d')];
            if ($keys[0] === '02-28' && ! $day->isLeapYear()) {
                $keys[] = '02-29';
                $feb29AsFeb28 = true;
            }

            foreach ($keys as $key) {
                $dateOfMonthDay[$key] = $day->toDateString();
                $monthDaysByYear[$day->year][] = $key;
            }
        }

        $monthDay = $this->monthDayExpression('l.fecha_nacimiento');

        $query = DB::table('lideres as l')
            ->where('l.campaign_id', $this->ownCampaignId())
            ->where('l.is_active', true)
            ->where(fn ($q) => $q->where('l.fallecido', false)->orWhereNull('l.fallecido'))
            ->whereNotNull('l.fecha_nacimiento')
            // Mayores de edad el día del cumpleaños: nacidos en el año Y-18 o antes, por cada año del rango.
            ->where(function ($q) use ($monthDay, $monthDaysByYear) {
                foreach ($monthDaysByYear as $year => $keys) {
                    $q->orWhere(function ($group) use ($monthDay, $year, $keys) {
                        $group->whereRaw(
                            "{$monthDay} IN (".implode(',', array_fill(0, count($keys), '?')).')',
                            $keys
                        )->where('l.fecha_nacimiento', '<', sprintf('%04d-01-01', $year - 17));
                    });
                }
            });

        foreach (['tipo', 'cargo', 'partido'] as $filter) {
            if (! empty($validated["filter_{$filter}"])) {
                $query->whereIn("l.{$filter}", $validated["filter_{$filter}"]);
            }
        }

        $this->restrictToUserTerritory($query, $request->user(), 'l.geographic_unit_id');

        // Orden por fecha de cumpleaños (el rango puede cruzar fin de año) y nombre.
        $orderDay = $feb29AsFeb28
            ? "CASE WHEN {$monthDay} = '02-29' THEN '02-28' ELSE {$monthDay} END"
            : $monthDay;

        $rows = (clone $query)
            ->select(['l.id', 'l.nombre', 'l.fecha_nacimiento', 'l.tipo', 'l.cargo', 'l.partido', 'l.municipio'])
            ->selectRaw("{$monthDay} AS month_day")
            ->selectRaw($this->leaderPhoneExpression().' AS phone')
            ->orderByRaw("CASE WHEN {$orderDay} < ? THEN 1 ELSE 0 END", [$from->format('m-d')])
            ->orderByRaw($orderDay)
            ->orderByRaw($this->contactNameOrderExpression('l.nombre'))
            ->orderBy('l.id')
            ->limit($limit + 1)
            ->get();

        $truncated = $rows->count() > $limit;
        $total = $truncated ? (clone $query)->count() : $rows->count();
        $rows = $rows->take($limit);

        $ids = $rows->pluck('id')->all();
        $withRecord = [];

        if ($ids !== []) {
            // Como birthdayHistory: envíos de cumpleaños de la campaña propia con person_id = id de la ficha, salvo
            // que el mismo id exista también en persons (no se puede saber a quién pertenece el envío).
            $ambiguous = array_flip(DB::table('persons')->whereIn('id', $ids)->pluck('id')->all());
            $withRecord = array_diff_key(
                array_flip(
                    DB::table('whatsapp_send_recipients as r')
                        ->join('whatsapp_sends as s', 's.id', '=', 'r.whatsapp_send_id')
                        ->where('s.campaign_id', $this->ownCampaignId())
                        ->where('s.campaign_type', 'birthday')
                        ->whereIn('r.person_id', $ids)
                        ->distinct()
                        ->pluck('r.person_id')
                        ->all()
                ),
                $ambiguous
            );
        }

        $recipients = [];
        foreach ($rows as $row) {
            $birthDate = substr((string) $row->fecha_nacimiento, 0, 10);
            $birthdayDate = $dateOfMonthDay[$row->month_day] ?? null;

            if ($birthdayDate === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDate)) {
                continue;
            }

            $recipients[] = [
                'id' => 'lider:'.$row->id,
                'name' => $row->nombre,
                'tipo' => $row->tipo,
                'cargo' => $row->cargo,
                'partido' => $row->partido,
                'municipio' => $row->municipio,
                'birth_date' => $birthDate,
                'birthday_date' => $birthdayDate,
                'phone' => (string) ($row->phone ?? ''),
                'tipo' => (string) ($row->tipo ?? ''),
                'cargo' => (string) ($row->cargo ?? ''),
                'partido' => (string) ($row->partido ?? ''),
                'whatsapp_record' => isset($withRecord[$row->id]),
            ];
        }

        $withCount = count(array_filter($recipients, fn ($r) => $r['whatsapp_record']));

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => $total,
            'shown' => count($recipients),
            'truncated' => $truncated,
            'limit' => $limit,
            'with_whatsapp_record' => $withCount,
            'without_whatsapp_record' => count($recipients) - $withCount,
            'recipients' => $recipients,
        ]);
    }

    // «MM-DD» of a date column, in SQL (PostgreSQL in production, SQLite in the tests).
    private function monthDayExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%m-%d', {$column})"
            : "to_char({$column}, 'MM-DD')";
    }

    // A user restricted to a territory only sees the fichas of it (the same rule as the screen's lideres).
    private function restrictToUserTerritory(QueryBuilder $query, $user, string $column): void
    {
        if ($user?->hasTerritoryScopeRestriction()) {
            $allowedGeoIds = $user->allowedGeoIds();

            if (! empty($allowedGeoIds)) {
                $query->whereIn($column, $allowedGeoIds);
            }
        }
    }

    /**
     * Historial de eventos para una fecha concreta.
     * Ruta web: /admin/whatsapp/events/history?date=YYYY-MM-DD
     */
    public function eventHistory(Request $request)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = $validated['date']
            ?? Carbon::now('America/Bogota')->toDateString();

        $sends = WhatsAppSend::query()
            ->with([
                'template:id,name,meta_name',
                'recipients:id,whatsapp_send_id,person_id,name,phone,status,error_reason,message_text,created_at,updated_at',
            ])
            ->where('campaign_id', $this->ownCampaignId())
            ->where('campaign_type', 'event')
            ->whereDate('campaign_date', $date)
            ->whereHas('template', function ($query) {
                $query->where('meta_name', 'invitacion_evento');
            })
            ->orderBy('id')
            ->get();

        $historySources = $this->historyRecipientSources(
            $sends->flatMap(fn (WhatsAppSend $send) => $send->recipients)
        );
        $recipients = $sends
            ->flatMap(function (WhatsAppSend $send) use ($historySources) {
                return $send->recipients->map(function (
                    WhatsAppSendRecipient $recipient
                ) use ($send, $historySources) {
                    $source = $historySources[$recipient->id] ?? [];

                    return [
                        'id' => $recipient->id,
                        'person_id' => $recipient->person_id,
                        'person_source' => $source['person_source'] ?? null,
                        'person_type' => $source['person_type'] ?? null,
                        'send_id' => $send->id,
                        'name' => $recipient->name,
                        'phone' => $recipient->phone,
                        'status' => $recipient->status,
                        'error_reason' => $recipient->error_reason,
                        'message_text' => $recipient->message_text,
                        'image_url' => $send->image_url,
                        'campaign_date' => $this->dateValue(
                            $send->campaign_date
                        ),
                        'created_at' => $recipient->created_at,
                        'updated_at' => $recipient->updated_at,
                    ];
                });
            })
            ->values();

        return response()->json([
            'date' => $date,
            'campaigns_count' => $sends->count(),
            'recipients_count' => $recipients->count(),
            'summary' => [
                'pendiente' => $recipients->where('status', 'pendiente')->count(),
                'enviando' => $recipients->where('status', 'enviando')->count(),
                'enviado' => $recipients->where('status', 'enviado')->count(),
                'leido' => $recipients->where('status', 'leido')->count(),
                'error' => $recipients->where('status', 'error')->count(),
            ],
            'recipients' => $recipients,
        ]);
    }

    /**
     * Ruta web: /admin/whatsapp/christmas/history?date=YYYY-MM-DD
     */
    public function christmasHistory(Request $request)
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = $validated['date']
            ?? Carbon::now('America/Bogota')->toDateString();

        $sends = WhatsAppSend::query()
            ->with('template:id,name,meta_name')
            ->where('campaign_id', $this->ownCampaignId())
            ->where('campaign_type', 'christmas')
            ->whereDate('campaign_date', $date)
            ->whereHas('template', function ($query) {
                $query->where('meta_name', 'navidad_jojo');
            })
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        // A Christmas send can reach the whole base: the totals come from SQL and only the first rows are listed.
        $statusCounts = WhatsAppSendRecipient::query()
            ->whereIn('whatsapp_send_id', $sends->keys())
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $limit = self::HISTORY_LIST_LIMIT;
        $rows = WhatsAppSendRecipient::query()
            ->whereIn('whatsapp_send_id', $sends->keys())
            ->select([
                'id', 'whatsapp_send_id', 'person_id', 'name', 'phone', 'status', 'error_reason', 'message_text',
                'created_at', 'updated_at',
            ])
            ->orderBy('whatsapp_send_id')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();
        $truncated = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $historySources = $this->historyRecipientSources($rows);

        $recipients = $rows
            ->map(function (WhatsAppSendRecipient $recipient) use ($sends, $historySources) {
                $send = $sends[$recipient->whatsapp_send_id];
                $source = $historySources[$recipient->id] ?? [];

                return [
                    'id' => $recipient->id,
                    'person_id' => $recipient->person_id,
                    'person_source' => $source['person_source'] ?? null,
                    'person_type' => $source['person_type'] ?? null,
                    'send_id' => $send->id,
                    'name' => $recipient->name,
                    'phone' => $recipient->phone,
                    'status' => $recipient->status,
                    'error_reason' => $recipient->error_reason,
                    'message_text' => $recipient->message_text,
                    'image_url' => $send->image_url,
                    'campaign_date' => $this->dateValue($send->campaign_date),
                    'created_at' => $recipient->created_at,
                    'updated_at' => $recipient->updated_at,
                ];
            })
            ->values();

        return response()->json([
            'date' => $date,
            'campaigns_count' => $sends->count(),
            'recipients_count' => (int) $statusCounts->sum(),
            'truncated' => $truncated,
            'summary' => [
                'pendiente' => (int) ($statusCounts['pendiente'] ?? 0),
                'enviando' => (int) ($statusCounts['enviando'] ?? 0),
                'enviado' => (int) ($statusCounts['enviado'] ?? 0),
                'leido' => (int) ($statusCounts['leido'] ?? 0),
                'error' => (int) ($statusCounts['error'] ?? 0),
            ],
            'recipients' => $recipients,
        ]);
    }

    public function updateHistoryRecipientPhone(Request $request, int $recipientId)
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:30', 'regex:/^[0-9+\s().-]+$/'],
        ]);
        // Digits without the 57 country code: what lideres.telefono holds and what is validated below.
        $phone = AttendeeInput::phone($validated['phone']);

        if ($phone === null || ! preg_match('/^3\d{9}$/', $phone)) {
            return response()->json([
                'message' => 'Ingresa un celular colombiano de 10 dígitos que empiece por 3 (se acepta el +57).',
            ], 422);
        }
        if (preg_match('/^3(\d)\1{8}$/', $phone) || $phone === '3123456789') {
            return response()->json([
                'message' => 'Ese número de celular no parece real. Revísalo e inténtalo de nuevo.',
            ], 422);
        }
        $phoneDigits = $phone;

        $updatedRecipient = DB::transaction(function () use (
            $recipientId,
            $phone,
            $phoneDigits
        ) {
            $recipient = WhatsAppSendRecipient::query()
                ->whereKey($recipientId)
                ->whereHas('send', function ($query) {
                    $query->where('campaign_id', $this->ownCampaignId())
                        ->where(function ($typeQuery) {
                            $typeQuery->where('campaign_type', 'birthday')
                                ->orWhere(function ($eventQuery) {
                                    $eventQuery->where('campaign_type', 'event')
                                        ->whereHas('template', fn ($templateQuery) => $templateQuery
                                            ->where('meta_name', 'invitacion_evento'));
                                })
                                ->orWhere(function ($christmasQuery) {
                                    $christmasQuery->where('campaign_type', 'christmas')
                                        ->whereHas('template', fn ($templateQuery) => $templateQuery
                                            ->where('meta_name', 'navidad_jojo'));
                                });
                        });
                })
                ->lockForUpdate()
                ->first();

            if (! $recipient) {
                abort(404, 'El destinatario no existe o no pertenece a esta campaña.');
            }

            $leader = DB::table('lideres')
                ->where('id', $recipient->person_id)
                ->where('campaign_id', $this->ownCampaignId())
                ->lockForUpdate()
                ->first();

            $person = Person::query()
                ->whereKey($recipient->person_id)
                ->whereNull('merged_into_id')
                ->lockForUpdate()
                ->first();

            if ($leader && $person) {
                abort(409, 'No se pudo identificar de forma única el registro de esta persona. Se requiere una revisión manual.');
            }

            if ($leader) {
                // A ficha outside the user's territory is refused before anything else is said about it.
                $this->authorizeLiderRow($leader, true);

                if ($leader->fallecido || ! $leader->is_active) {
                    abort(422, $leader->fallecido
                        ? 'Esta persona figura como fallecida y no recibe mensajes. No se cambió el celular.'
                        : 'Esta persona está inactiva y no recibe mensajes. No se cambió el celular.');
                }

                // The ficha may already have saved this phone. Avoid a second write and audit in that case.
                if ($this->historyPhoneKey($leader->telefono) !== $this->historyPhoneKey($phone)) {
                    $action = app(UpdateVotante::class);
                    $action->handle($leader->id, ['telefono' => $phone]);
                    $this->auditHistoryPhone('lider', $leader->id, $recipient->id, $action->before, $action->after);
                }
                // lideres.telefono holds the 10 digits, and so does the recipient of a ficha (birthday list).
                $recipientPhone = $phone;
            } elseif ($person && $this->includesPersons()) {
                $this->authorizePersonOrLider($person->id, true);
                // person_contact_points.value_normalized is E.164 (+57...), and so is the recipient of a person.
                $recipientPhone = $this->normalizedHistoryPhone($phoneDigits);
                $contacts = PersonContactPoint::query()
                    ->where('person_id', $person->id)
                    ->where('type', 'mobile')
                    ->where('is_current', true)
                    ->lockForUpdate()
                    ->get();

                $oldPhoneKey = $this->historyPhoneKey($recipient->phone);
                $matchingContacts = $oldPhoneKey === ''
                    ? collect()
                    : $contacts->filter(fn (PersonContactPoint $contact) => (
                        $this->historyPhoneKey($contact->value_normalized)
                            === $oldPhoneKey
                        || $this->historyPhoneKey($contact->value_raw)
                            === $oldPhoneKey
                    ));
                $matchingRequestedContacts = $contacts->filter(fn (PersonContactPoint $contact) => (
                    $this->historyPhoneKey($contact->value_normalized)
                        === $this->historyPhoneKey($recipientPhone)
                    || $this->historyPhoneKey($contact->value_raw)
                        === $this->historyPhoneKey($recipientPhone)
                ));

                if ($contacts->isEmpty()) {
                    PersonContactPoint::create([
                        'person_id' => $person->id,
                        'type' => 'mobile',
                        'value_raw' => $phone,
                        'value_normalized' => $recipientPhone,
                        'is_current' => true,
                        'data_classification' => 'confidential',
                    ]);
                    $this->auditHistoryPhone('persona', $person->id, $recipient->id, [], ['telefono' => $recipientPhone]);
                } elseif ($matchingContacts->count() !== 1 && ! (
                    $matchingContacts->isEmpty() && $matchingRequestedContacts->count() === 1
                )) {
                    abort(409, $matchingContacts->isNotEmpty()
                        ? 'No se pudo actualizar el celular porque esta persona tiene varios contactos actuales con el mismo número registrado en el historial. Revisa sus contactos antes de realizar el cambio.'
                        : 'No se pudo actualizar el celular porque el número del historial no coincide con ninguno de los celulares actuales de esta persona. Revisa sus contactos antes de realizar el cambio.');
                } elseif ($matchingContacts->count() === 1) {
                    $contact = $matchingContacts->first();
                    $previous = $contact->value_normalized ?: $contact->value_raw;
                    $contact->update([
                        'value_raw' => $phone,
                        'value_normalized' => $recipientPhone,
                    ]);
                    $this->auditHistoryPhone('persona', $person->id, $recipient->id, ['telefono' => $previous], ['telefono' => $recipientPhone]);
                }
            } else {
                abort(404, 'No se encontró el registro personal del destinatario en esta campaña.');
            }

            $recipient->update(['phone' => $recipientPhone]);

            return $recipient->fresh();
        });

        return response()->json([
            'success' => true,
            'recipient_id' => $updatedRecipient->id,
            'phone' => $updatedRecipient->phone,
        ]);
    }

    /**
     * Resolve the table and ficha kind for history recipients. A collision between persons and
     * this campaign's lideres must remain unopenable because the send stores no source discriminator.
     */
    private function historyRecipientSources(Collection $recipients): array
    {
        $ids = $recipients->pluck('person_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $persons = $this->includesPersons()
            ? Person::query()->whereIn('id', $ids)->whereNull('merged_into_id')->pluck('id')->flip()
            : collect();
        $leaders = Lider::query()
            ->where('campaign_id', $this->ownCampaignId())
            ->whereIn('id', $ids)
            ->get(['id', 'tipo'])
            ->keyBy('id');

        return $recipients->mapWithKeys(function (WhatsAppSendRecipient $recipient) use ($persons, $leaders) {
            $personId = $recipient->person_id;
            $isPerson = $persons->has($personId);
            $leader = $leaders->get($personId);
            $isLeader = $leader !== null;
            $source = $isPerson === $isLeader ? null : ($isPerson ? 'persons' : 'lideres');
            $type = $source === 'persons'
                ? 'persona'
                : ($source === 'lideres' ? ($leader->tipo === Lider::TIPO_VOTANTE ? 'votante' : 'lider') : null);

            return [$recipient->id => [
                'person_source' => $source,
                'person_type' => $type,
            ]];
        })->all();
    }

    // Trace on the ficha or person itself; AuditLog masks the numbers to their last 4 digits.
    private function auditHistoryPhone(string $entity, string $id, int $recipientId, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }

        AuditLog::create([
            'user_id' => request()->user()?->id,
            'action' => 'WHATSAPP_HISTORY_PHONE_UPDATE',
            'entity_type' => $entity,
            'entity_id' => $id,
            'metadata' => ['recipient_id' => $recipientId],
            'before_state' => $before ?: null,
            'after_state' => $after,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function historyPhoneKey(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) === 12 && str_starts_with($digits, '57')
            ? substr($digits, 2)
            : $digits;
    }

    private function normalizedHistoryPhone(string $digits): string
    {
        return strlen($digits) === 10
            ? '+57'.$digits
            : '+'.$digits;
    }

    // Bulk WhatsApp works on the user's OWN campaign only: its templates, its sends and its lideres, never a
    // subcampaign's (the root campaign does not message the lideres of its subcampaigns).
    // The own campaign's lideres as WhatsApp contacts, as a query (a campaign has tens of thousands): territory,
    // search and the oscarfc birthday month/day from $input. The phone is the ficha's or its first active contact.
    private function lideresContacts($user, ?WhatsAppTemplate $template, array $input): QueryBuilder
    {
        $firstContact = DB::table('lider_contactos as c')
            ->select('c.valor')
            ->whereColumn('c.lider_id', 'l.id')
            ->where(fn ($cq) => $this->contactoActivo($cq, 'c.estado'))
            ->orderByDesc('c.principal')
            ->orderBy('c.id')
            ->limit(1);

        // Inactive fichas (minors, deceased, without municipio) never receive messages.
        $query = DB::table('lideres as l')
            ->leftJoin('geographic_units as g', 'g.id', '=', 'l.geographic_unit_id')
            ->where('l.campaign_id', $this->ownCampaignId())
            ->where('l.is_active', true)
            ->where(fn ($q) => $q->where('l.fallecido', false)->orWhereNull('l.fallecido'))
            // Nor minors (Ley 1581 art. 7): an active ficha created by hand may still be one.
            ->where(fn ($q) => $q->whereNull('l.fecha_nacimiento')
                ->orWhereDate('l.fecha_nacimiento', '<=', Carbon::now('America/Bogota')->subYears(18)->toDateString()))
            ->select([
                'l.id', 'l.nombre', 'l.telefono', 'l.fecha_nacimiento', 'l.municipio as lider_municipio',
                'g.canonical_name as geo_municipio', 'l.partido', 'l.cargo', 'l.provincia', 'l.tipo', 'l.profesion',
                'l.barrio', 'l.is_active',
            ])
            ->selectSub($firstContact, 'contacto');

        $this->restrictToUserTerritory($query, $user, 'l.geographic_unit_id');

        if ($search = trim((string) ($input['search'] ?? ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('l.nombre', 'ilike', "%{$search}%")
                    ->orWhere('l.telefono', 'ilike', "%{$search}%")
                    ->orWhereExists(function ($cq) use ($search) {
                        $cq->select(DB::raw(1))
                            ->from('lider_contactos as cs')
                            ->whereColumn('cs.lider_id', 'l.id')
                            ->where('cs.valor', 'ilike', "%{$search}%");
                    });
            });
        }

        if ($template?->meta_name === 'oscarfc') {
            $birthMonth = (int) ($input['birth_month'] ?? 0);
            $birthDay = (int) ($input['birth_day'] ?? 0);

            if ($birthMonth >= 1 && $birthMonth <= 12) {
                $query->whereMonth('l.fecha_nacimiento', $birthMonth);
            }

            if ($birthDay >= 1 && $birthDay <= 31) {
                $query->whereDay('l.fecha_nacimiento', $birthDay);
            }
        }

        return $query;
    }

    private function leaderPhoneExpression(): string
    {
        return "CASE WHEN l.telefono IS NULL OR l.telefono = '' OR l.telefono = '0' THEN ("
            ."SELECT c.valor FROM lider_contactos AS c "
            ."WHERE c.lider_id = l.id "
            ."AND (c.estado IS NULL OR c.estado <> 'inactivo') "
            ."ORDER BY c.principal DESC, c.id ASC LIMIT 1) ELSE l.telefono END";
    }

    // How many different phones the lideres query would send to (a ficha's own number, or its first active contact), without
    // reading the fichas: COUNT(DISTINCT phone) over the same filters. $excludedIds do not count.
    private function distinctLeaderPhones(QueryBuilder $query, array $excludedIds): int
    {
        $phone = $this->leaderPhoneExpression();
        $counted = (clone $query)
            ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['select'])
            ->when($excludedIds !== [], fn ($q) => $q->whereNotIn('l.id', $excludedIds))
            ->selectRaw("{$phone} AS phone")
            ->whereRaw("{$phone} IS NOT NULL")
            ->whereRaw("{$phone} <> ''");

        return (int) DB::query()->fromSub($counted, 'phones')->selectRaw('COUNT(DISTINCT phone) AS aggregate')->value('aggregate');
    }

    // A contact of a ficha is usable unless it is marked inactive: lider_contactos.estado is text («activo» / «inactivo»), never
    // a boolean (comparing it with true is an error in PostgreSQL). Empty counts as active, as AddContacto's default does.
    private function contactoActivo($query, string $column): void
    {
        $query->whereNull($column)->orWhere($column, '<>', 'inactivo');
    }

    // Spanish natural order of names: without accents or case («Álvaro» sits with the A's, «ana» with «Ana»). The SQL and the PHP
    // sort use the same key (unaccent+lower / ascii+lower, then by bytes) so a page and a dedupe never disagree.
    private function compareContactOrder(array $a, array $b): int
    {
        $key = fn (array $c) => Str::lower(Str::ascii((string) ($c['name'] ?? '')));
        $nameComparison = strcmp($key($a), $key($b));

        return $nameComparison !== 0
            ? $nameComparison
            : strcmp(
                (string) ($a['id'] ?? ''),
                (string) ($b['id'] ?? '')
            );
    }

    private function contactNameOrderExpression(string $column): string
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? "unaccent(lower({$column})) COLLATE \"C\""
            : "lower({$column})";
    }

    // The template's filters (filter_provincia...: the value contains the text, ignoring case) and its birthday,
    // over the lideres query.
    private function applyContactFilters(QueryBuilder $query, ?WhatsAppTemplate $template, array $input, $user): void
    {
        $configuredFilters = $template?->filters ?? [];

        foreach (self::CONTACT_FILTER_SQL as $field => $expression) {
            $rawValue = $input["filter_{$field}"] ?? [];

            $values = is_array($rawValue)
                ? $rawValue
                : [$rawValue];

            $values = array_values(array_filter(
                array_map(
                    static fn ($value) => trim((string) $value),
                    $values
                ),
                static fn ($value) => $value !== ''
            ));

            if (
                count($values) > 0
                && in_array($field, $configuredFilters, true)
            ) {
                $query->where(function ($subQuery) use ($expression, $values) {
                    foreach ($values as $value) {
                        $escapedValue = str_replace(
                            ['\\', '%', '_'],
                            ['\\\\', '\\%', '\\_'],
                            $value
                        );

                        $subQuery->orWhere(
                            DB::raw($expression),
                            'ilike',
                            '%'.$escapedValue.'%'
                        );
                    }
                });
            }
        }

        $minReferidos = $this->minReferidos($template, $input);

        if ($minReferidos !== null) {
            $referidosQuery = DB::table('lideres as r')
                ->where('r.is_active', true)
                ->whereNotNull('r.referente_documento')
                ->where('r.referente_documento', '!=', '')
                ->groupBy('r.campaign_id', 'r.referente_documento')
                ->select('r.campaign_id', 'r.referente_documento')
                ->selectRaw('COUNT(*) as total_referidos');

            $this->restrictToUserTerritory(
                $referidosQuery,
                $user,
                'r.geographic_unit_id'
            );

            $query->leftJoinSub($referidosQuery, 'rc', function ($join) {
                $join->on('rc.campaign_id', '=', 'l.campaign_id')
                    ->on('rc.referente_documento', '=', 'l.cedula');
            });

            $query->whereRaw(
                'COALESCE(rc.total_referidos, 0) >= ?',
                [$minReferidos]
            );
        }

        $birthday = $this->templateBirthday($template, $input);

        if ($birthday) {
            $query->whereMonth('l.fecha_nacimiento', $birthday->month)
                ->whereDay('l.fecha_nacimiento', $birthday->day);
        }
    }

    // Minimum of referidos asked by the screen: only when the template has that filter and the value is a whole number
    // between 0 and the same cap prepare validates (anything else is ignored here; prepare refuses it with a 422 before it gets this far).
    private function minReferidos(?WhatsAppTemplate $template, array $input): ?int
    {
        $raw = $input['filter_referidos'] ?? null;
        if (! in_array('referidos', $template?->filters ?? [], true) || ! is_scalar($raw)) {
            return null;
        }

        $min = filter_var($raw, FILTER_VALIDATE_INT);

        return $min !== false && $min >= 0 && $min <= self::MAX_MIN_REFERIDOS ? $min : null;
    }

    // The electoral persons have no referidos (they count as 0): a minimum above 0 leaves them out of the screen, the
    // count and the send alike, the same way the profession and neighbourhood filters leave out whoever has none.
    private function personsExcludedByReferidos(?WhatsAppTemplate $template, array $input): bool
    {
        return ($this->minReferidos($template, $input) ?? 0) > 0;
    }

    // The screen sends a single value as text and several as a list: both reach the filters as a list of distinct,
    // trimmed, non-empty texts (anything that is not text is left as it came so the validation refuses it; a null is a blank).
    private function normalizeFilterInput(Request $request): void
    {
        $normalized = [];

        foreach (array_keys(self::CONTACT_FILTER_SQL) as $field) {
            $key = "filter_{$field}";
            if (! $request->exists($key)) {
                continue;
            }

            $raw = $request->input($key);
            $values = is_array($raw) ? $raw : [$raw];
            $clean = [];

            foreach ($values as $value) {
                if ($value === null) {
                    continue;
                }
                if (is_scalar($value)) {
                    $value = trim((string) $value);
                    if ($value === '') {
                        continue;
                    }
                }
                if (! in_array($value, $clean, true)) {
                    $clean[] = $value;
                }
            }

            $normalized[$key] = $clean;
        }

        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }

    // The same template filters over contacts already in memory (the electoral persons).
    private function filterContacts(Collection $contacts, ?WhatsAppTemplate $template, array $input): Collection
    {
        $configuredFilters = $template?->filters ?? [];

        foreach (array_keys(self::CONTACT_FILTER_SQL) as $field) {
            $rawValue = $input["filter_{$field}"] ?? [];

            $values = is_array($rawValue)
                ? $rawValue
                : [$rawValue];

            $values = array_values(array_filter(
                array_map(
                    static fn ($value) => trim((string) $value),
                    $values
                ),
                static fn ($value) => $value !== ''
            ));

            if (
                count($values) > 0
                && in_array($field, $configuredFilters, true)
            ) {
                $contacts = $contacts->filter(function ($contact) use ($field, $values) {
                    $contactValue = mb_strtolower((string) ($contact[$field] ?? ''));

                    if ($contactValue === '') {
                        return false;
                    }

                    foreach ($values as $value) {
                        if (str_contains($contactValue, mb_strtolower($value))) {
                            return true;
                        }
                    }

                    return false;
                });
            }
        }

        $birthday = $this->templateBirthday($template, $input);
        if ($birthday) {
            $contacts = $contacts->filter(function ($contact) use ($birthday) {
                $birthDate = $contact['birth_date'] ?? null;

                if (!$birthDate) {
                    return false;
                }

                try {
                    $date = Carbon::parse($birthDate);

                    return $date->month === $birthday->month
                        && $date->day === $birthday->day;
                } catch (\Throwable $exception) {
                    return false;
                }
            });
        }

        return $contacts->values();
    }

    // The "cumpleaños" filter of a template that has it (not oscarfc, which has its own month/day); null when unset
    // or not a valid date.
    private function templateBirthday(?WhatsAppTemplate $template, array $input): ?Carbon
    {
        if (
            !in_array('cumpleanos', $template?->filters ?? [], true)
            || $template?->meta_name === 'oscarfc'
        ) {
            return null;
        }

        $value = trim((string) ($input['filter_cumpleanos'] ?? ''));
        if ($value === '') {
            return null;
        }

        try {
            $birthday = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable $exception) {
            return null;
        }

        return $birthday && $birthday->format('Y-m-d') === $value ? $birthday : null;
    }

    // Filter values of the screen: the persons' plus the distinct values of the lideres (before the template filters).
    private function filterOptions(Collection $persons, ?QueryBuilder $lideres): array
    {
        $filterOptions = [];

        foreach (self::CONTACT_FILTER_SQL as $field => $expression) {
            $values = $persons->pluck($field);

            if ($lideres) {
                $values = $values->concat(
                    $lideres->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                        ->cloneWithoutBindings(['select'])
                        ->selectRaw("{$expression} as valor")
                        ->distinct()
                        ->orderBy('valor')
                        ->limit(self::FILTER_OPTIONS_LIMIT)
                        ->pluck('valor')
                );
            }

            $filterOptions[$field] = $values
                ->filter(fn ($value) => $value !== null && trim((string) $value) !== '')
                ->map(fn ($value) => trim((string) $value))
                ->unique()
                ->sort(fn ($a, $b) => strcasecmp($a, $b))
                ->values()
                ->all();
        }

        return $filterOptions;
    }

    // Rows of lideresContacts() in the shape the screen and the send use.
    private function contactRows(Collection $rows): Collection
    {
        return $rows->map(fn ($lider) => [
            'id' => $lider->id,
            'name' => $lider->nombre,
            'phone' => $lider->telefono ?: $lider->contacto,
            'birth_date' => $this->dateValue($lider->fecha_nacimiento),
            'municipio' => $lider->geo_municipio ?? $lider->lider_municipio,
            'partido' => $lider->partido,
            'cargo' => $lider->cargo,
            'tipo_registro' => 'Líder',
            'tipo' => $lider->tipo,
            'provincia' => $lider->provincia,
            'profesion' => $lider->profesion,
            'barrio' => $lider->barrio,
            'estado' => $lider->is_active ? 'Activo' : 'Inactivo',
            'source' => 'lider',
        ]);
    }

    private function ownCampaignId(): string
    {
        return app(CurrentCampaign::class)->ownId();
    }

    private function ownTemplates()
    {
        return WhatsAppTemplate::query()->where('campaign_id', $this->ownCampaignId());
    }

    // Electoral persons are shared platform data: only the platform (superadmin, root campaign) messages them.
    private function includesPersons(): bool
    {
        return app(CurrentCampaign::class)->canEditElectoral();
    }

    // A send belongs to the campaign of its template, also when n8n creates it without a user.
    private function createSend(WhatsAppTemplate $template, array $attributes): WhatsAppSend
    {
        $send = new WhatsAppSend(['template_id' => $template->id, ...$attributes]);
        $send->forceFill(['campaign_id' => $template->campaign_id])->save();

        return $send;
    }

    // Campaigns allowed to send WhatsApp messages to their lideres.
    private function whatsappCampaignIds()
    {
        return DB::table('campaigns')->where('whatsapp_enabled', true)->select('id');
    }

    /**
     * Verifica el token sin exponerlo en respuestas ni registros.
     */
    private function hasValidBirthdayToken(Request $request): bool
    {
        $configuredToken = (string) config('services.n8n.birthday_token');

        if ($configuredToken === '') {
            return false;
        }

        $providedToken = (string) $request->header('X-Birthday-Token');

        if ($providedToken === '') {
            $authorization = (string) $request->header('Authorization');

            if (str_starts_with($authorization, 'Bearer ')) {
                $providedToken = substr($authorization, 7);
            }
        }

        return $providedToken !== ''
            && hash_equals($configuredToken, $providedToken);
    }

    /**
     * Convierte fechas Carbon o cadenas a YYYY-MM-DD.
     */
    private function dateValue($value): ?string
    {
        if (!$value) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
