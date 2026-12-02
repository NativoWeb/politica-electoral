<?php

namespace App\Actions\Eventos;

use App\Models\AuditLog;
use App\Models\CampaignEvent;
use App\Models\ElectoralCampaign;
use App\Services\CampanasElectorales\ElectoralCampaignAccess;
use App\Support\Features;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// The electoral campaigns an event is for (docs/campanas-electorales.md, fase D). Only with the module on and
// view.campanas or manage.campanas; written by whoever may edit the event (manage.eventos). Always campaigns of the
// event's own grupo político that the user sees in their territory; a new association needs an active campaign.
// Associating never confirms the attendees.
class SyncElectoralCampaigns
{
    public const FIELD = 'electoral_campaign_ids';

    public const TABLE = 'electoral_campaign_events';

    public const NO_EXISTE = 'Una campaña electoral elegida no existe o no es de este grupo político.';

    public function __construct(private readonly ElectoralCampaignAccess $access) {}

    public function enabled(): bool
    {
        $user = $this->access->user();

        return $user !== null && Features::enabledFor('campanas', $user)
            && ($user->hasPermission('view.campanas') || $user->hasPermission('manage.campanas'));
    }

    // Active campaigns of $grupo for the form: [{id, nombre, cargo, anio, activa}], or null without the field.
    public function opciones(?string $grupo): ?array
    {
        if ($grupo === null || ! $this->enabled()) {
            return null;
        }

        return $this->alcanzables($grupo)->filter(fn (ElectoralCampaign $c) => $c->isActive())
            ->sortBy(fn (ElectoralCampaign $c) => mb_strtolower($c->name))
            ->map(fn (ElectoralCampaign $c) => self::fila($c))->values()->all();
    }

    // The campaigns of the event the user sees, for the detail and the form, or null without the field.
    public function asociadas(CampaignEvent $event): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->access->query()
            ->whereIn('id', DB::table(self::TABLE)->where('event_id', $event->id)->select('electoral_campaign_id'))
            ->orderBy('name')->get()
            ->filter(fn (ElectoralCampaign $c) => $this->access->crossesTerritory($c))
            ->map(fn (ElectoralCampaign $c) => self::fila($c))->values()->all();
    }

    public function idsDe(string $eventId): array
    {
        return DB::table(self::TABLE)->where('event_id', $eventId)->pluck('electoral_campaign_id')->map(fn ($id) => (string) $id)->all();
    }

    // The ids the event keeps: the requested ones plus those the user cannot reach (other territory), never touched.
    // 422 under electoral_campaign_ids for a campaign of another group, unseen, or archived and not already there.
    public function resolver(string $grupo, array $actuales, array $pedidas): array
    {
        $alcanzables = $this->alcanzables($grupo);
        foreach ($pedidas as $id) {
            $c = $alcanzables->get($id);
            if (! $c) {
                throw ValidationException::withMessages([self::FIELD => self::NO_EXISTE]);
            }
            if (! $c->isActive() && ! in_array($id, $actuales, true)) {
                throw ValidationException::withMessages([self::FIELD => "La campaña «{$c->name}» está archivada: no se le pueden asociar eventos nuevos."]);
            }
        }
        $fuera = array_diff($actuales, $alcanzables->keys()->all());

        return array_values(array_unique([...$fuera, ...$pedidas]));
    }

    // Call inside the transaction of the event, after locking its row.
    public function guardar(CampaignEvent $event, array $antes, array $despues): void
    {
        sort($antes);
        sort($despues);
        if ($antes === $despues) {
            return;
        }
        $user = $this->access->user();
        DB::table(self::TABLE)->where('event_id', $event->id)
            ->when($despues !== [], fn ($q) => $q->whereNotIn('electoral_campaign_id', $despues))->delete();
        $now = now();
        DB::table(self::TABLE)->insertOrIgnore(array_map(fn ($id) => [
            'electoral_campaign_id' => $id, 'event_id' => $event->id, 'created_by' => $user?->id, 'created_at' => $now,
        ], array_values(array_diff($despues, $antes))));

        AuditLog::create([
            'user_id' => $user?->id,
            'action' => 'event.electoral_campaigns.updated',
            'entity_type' => 'evento',
            'entity_id' => $event->id,
            'metadata' => ['agregadas' => array_values(array_diff($despues, $antes)), 'quitadas' => array_values(array_diff($antes, $despues))],
            'before_state' => [self::FIELD => $antes],
            'after_state' => [self::FIELD => $despues],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    // Campaigns of $grupo the user sees in their territory, any status, by id.
    private function alcanzables(string $grupo): Collection
    {
        return $this->access->query()->where('campaign_id', $grupo)->get()
            ->filter(fn (ElectoralCampaign $c) => $this->access->crossesTerritory($c))
            ->keyBy(fn (ElectoralCampaign $c) => (string) $c->id);
    }

    private static function fila(ElectoralCampaign $c): array
    {
        return ['id' => $c->id, 'nombre' => $c->name, 'cargo' => $c->cargoLabel(), 'anio' => $c->election_year, 'activa' => $c->isActive()];
    }
}
