<?php

namespace App\Console\Commands;

use App\Mail\DailyAgentReport;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The daily agent report of §10, sent each evening to directors.
 *
 * §17 fixes the hour at 18h00, Niger time. The report is stored as well as
 * sent: §10 says it is "également disponible à l'écran", and a director who
 * missed the mail should still find yesterday's figures.
 *
 * The figures come from user_activity, the same source the supervision
 * dashboard reads, so the screen and the mail cannot disagree.
 */
class GenerateDailyAgentReports extends Command
{
    protected $signature = 'anpe:daily-reports
                            {--date= : The day to report on, defaults to today}
                            {--no-mail : Build the reports without sending them}';

    protected $description = "Builds each agent's daily report and mails it to their directors";

    /** The roles whose work the report covers. */
    private const AGENT_ROLES = [
        'conseiller', 'agent_visas', 'representant_ministeriel', 'directeur',
    ];

    public function handle(): int
    {
        $date = $this->option('date') ?: now()->toDateString();

        $agents = User::whereIn('role', self::AGENT_ROLES)
            ->where('statut', 'valide')
            ->orderBy('name')
            ->get();

        $built = 0;

        foreach ($agents as $agent) {
            $counts = $this->countsFor($agent->id, $date);

            // A row per agent per day, rewritten if the command runs twice,
            // so a re-run corrects the day rather than duplicating it.
            DB::table('daily_agent_reports')->updateOrInsert(
                ['user_id' => $agent->id, 'date_rapport' => $date],
                $counts + ['updated_at' => now(), 'created_at' => now()],
            );

            $built++;
        }

        $this->info("Rapports du {$date} : {$built}.");

        if ($this->option('no-mail')) {
            return self::SUCCESS;
        }

        $this->mailDirectors($date);

        return self::SUCCESS;
    }

    /**
     * One agent's figures for the day, by the §10 headings.
     *
     * @return array<string, mixed>
     */
    private function countsFor(int $userId, string $date): array
    {
        $byType = DB::table('user_activity')
            ->where('user_id', $userId)
            ->whereDate('effectue_at', $date)
            ->selectRaw('type, count(*) as n')
            ->groupBy('type')
            ->pluck('n', 'type');

        $comptes = (int) ($byType['validation_compte'] ?? 0);
        $offres = (int) ($byType['validation_offre'] ?? 0);
        $visas = (int) ($byType['traitement_visa'] ?? 0);
        $total = (int) $byType->sum();

        return [
            'comptes_valides' => $comptes,
            'offres_validees' => $offres,
            'dossiers_traites' => $visas,
            'autres_actions' => max($total - $comptes - $offres - $visas, 0),
            'delai_moyen' => $this->averageHandlingTime($userId, $date),
        ];
    }

    /**
     * Average time between an agent's actions, as §10's "délai moyen de
     * traitement". Fewer than two actions leaves it unknown rather than
     * reporting zero, which would read as instant.
     */
    private function averageHandlingTime(int $userId, string $date): ?string
    {
        $times = DB::table('user_activity')
            ->where('user_id', $userId)
            ->whereDate('effectue_at', $date)
            ->orderBy('effectue_at')
            ->pluck('effectue_at');

        if ($times->count() < 2) {
            return null;
        }

        $first = strtotime((string) $times->first());
        $last = strtotime((string) $times->last());
        $gaps = $times->count() - 1;

        $minutes = (int) round((($last - $first) / 60) / max($gaps, 1));

        return $minutes >= 60
            ? sprintf('%dh%02d', intdiv($minutes, 60), $minutes % 60)
            : $minutes.' min';
    }

    /** Sends each director the day's figures for the agents they supervise. */
    private function mailDirectors(string $date): void
    {
        $directors = User::where('role', 'directeur')
            ->where('statut', 'valide')
            ->whereNotNull('email')
            ->get();

        foreach ($directors as $director) {
            // §5.2: a regional director sees their region; a national one,
            // with no region, sees every region.
            $rows = DB::table('daily_agent_reports as r')
                ->join('users as u', 'u.id', '=', 'r.user_id')
                ->leftJoin('regions as g', 'g.id', '=', 'u.region_id')
                ->where('r.date_rapport', $date)
                ->when(
                    $director->region_id !== null,
                    fn ($q) => $q->where('u.region_id', $director->region_id),
                )
                ->orderBy('u.name')
                ->get([
                    'u.name', 'u.role', 'u.matricule', 'g.nom as region',
                    'r.comptes_valides', 'r.offres_validees',
                    'r.dossiers_traites', 'r.autres_actions', 'r.delai_moyen',
                ]);

            // A director is an agent too, so their own all-zero row is always
            // present and isEmpty() alone would never hold. What makes the
            // mail worth sending is a day with work in it.
            $worked = $rows->contains(
                fn ($r) => $r->comptes_valides + $r->offres_validees
                    + $r->dossiers_traites + $r->autres_actions > 0,
            );

            if (! $worked) {
                continue;
            }

            try {
                Mail::to($director->email)->send(
                    new DailyAgentReport($date, $director->name, $rows->all()),
                );
            } catch (\Throwable $e) {
                // One director's mail failing must not stop the others, and
                // the reports are already stored for the screen either way.
                $this->warn("Envoi au directeur {$director->email} : {$e->getMessage()}");
            }
        }
    }
}
