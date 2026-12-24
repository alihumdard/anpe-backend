<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\VisaApplication;
use App\Models\VisaDocument;
use App\Services\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The pieces filed against a work visa application (§9.5, step 2).
 *
 * Step 2 of the circuit is "contrôle des pièces", and the platform cannot
 * check pieces nobody can file: the circuit was complete but had no way to
 * attach a passport or a contract to a file.
 *
 * Uploads go to the private disk, never under public/, because they are
 * passports, diplomas and criminal records. §7.2 requires exactly that, and
 * they are read back through `download`, which checks the caller first.
 */
class VisaDocumentController extends Controller
{
    private const DISK = 'local';

    /** Lists the required pieces and what has been filed against each. */
    public function index(Request $request, string $reference): JsonResponse
    {
        $file = $this->authorizedFile($request, $reference);

        $filed = VisaDocument::where('visa_application_id', $file->id)
            ->get()
            ->keyBy('type');

        // Driven by the reference table, so an administrator adding a
        // required piece shows it here without a code change.
        $required = DB::table('visa_required_documents')->orderBy('id')->get();

        $pieces = $required->map(function ($piece) use ($filed) {
            $document = $filed->get($piece->code);

            return [
                'code' => $piece->code,
                'libelle' => $piece->libelle,
                'obligatoire' => (bool) $piece->obligatoire,
                'document' => $document === null ? null : $this->present($document),
                'statut' => $document?->statut ?? 'a_fournir',
            ];
        })->all();

        return response()->json([
            'data' => $pieces,
            'meta' => $this->completeness($file),
        ]);
    }

    /** The employer files one piece against their application. */
    public function store(Request $request, string $reference): JsonResponse
    {
        $file = $this->authorizedFile($request, $reference);

        $codes = DB::table('visa_required_documents')->pluck('code')->all();

        $data = $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', $codes)],
            'fichier' => ['required', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        $upload = $request->file('fichier');
        $path = $upload->store("visa-documents/{$file->reference}", self::DISK);

        $existing = VisaDocument::where('visa_application_id', $file->id)
            ->where('type', $data['type'])
            ->first();

        // One piece per type: re-filing a passport replaces the previous
        // scan rather than leaving the agent two to choose between.
        if ($existing !== null && $existing->chemin !== null) {
            Storage::disk(self::DISK)->delete($existing->chemin);
        }

        $requiredId = DB::table('visa_required_documents')
            ->where('code', $data['type'])
            ->value('id');

        $document = VisaDocument::updateOrCreate(
            ['visa_application_id' => $file->id, 'type' => $data['type']],
            [
                'visa_required_document_id' => $requiredId,
                'fichier' => $upload->getClientOriginalName(),
                'chemin' => $path,
                // A re-filed piece goes back into the agent's queue.
                'statut' => 'depose',
            ],
        );

        AuditTrail::record(
            $request,
            action: 'visa.piece.depot',
            module: 'visas',
            entite: $file->reference.'/'.$data['type'],
            apres: ['statut' => 'depose'],
            criticite: AuditTrail::LOW,
        );

        return response()->json([
            'data' => $this->present($document),
            'meta' => $this->completeness($file),
        ], 201);
    }

    /**
     * An ANPE agent accepts or refuses a filed piece — the §9.5 step 2
     * control. The employer files; only staff rule on it, or the control
     * would mean nothing. A refusal carries its reason, because the
     * employer is told it and has to act on it.
     */
    public function decide(Request $request, string $reference, string $id): JsonResponse
    {
        $file = VisaApplication::where('reference', $reference)->firstOrFail();

        $user = $request->user();
        abort_if(
            $user === null || in_array($user->role, ['demandeur', 'employeur'], true),
            403,
            "Seul un agent de l'ANPE peut statuer sur une piece.",
        );

        $data = $request->validate([
            'statut' => ['required', 'string', 'in:valide,rejete'],
            'motif' => ['required_if:statut,rejete', 'nullable', 'string', 'max:1000'],
        ]);

        $document = VisaDocument::where('visa_application_id', $file->id)
            ->where('id', $id)
            ->firstOrFail();

        $before = $document->statut;

        $document->update([
            'statut' => $data['statut'],
            'motif' => $data['statut'] === 'rejete' ? $data['motif'] : null,
        ]);

        AuditTrail::record(
            $request,
            action: 'visa.piece.'.$data['statut'],
            module: 'visas',
            entite: $file->reference.'/'.$document->type,
            avant: ['statut' => $before],
            apres: ['statut' => $data['statut'], 'motif' => $data['motif'] ?? null],
            criticite: $data['statut'] === 'rejete'
                ? AuditTrail::MEDIUM
                : AuditTrail::LOW,
        );

        return response()->json([
            'data' => $this->present($document->fresh()),
            'meta' => $this->completeness($file),
        ]);
    }

    /** Streams a filed piece back to a caller allowed to see it. */
    public function download(Request $request, string $reference, string $id)
    {
        $file = $this->authorizedFile($request, $reference);

        $document = VisaDocument::where('visa_application_id', $file->id)
            ->where('id', $id)
            ->firstOrFail();

        abort_if($document->chemin === null, 404, 'Fichier introuvable.');
        abort_unless(
            Storage::disk(self::DISK)->exists($document->chemin),
            404,
            'Fichier introuvable.',
        );

        return Storage::disk(self::DISK)->download(
            $document->chemin,
            $document->fichier ?? 'piece',
        );
    }

    /**
     * Whether every obligatory piece is in, which is what step 2 turns on.
     *
     * @return array<string, mixed>
     */
    private function completeness(VisaApplication $file): array
    {
        $obligatory = DB::table('visa_required_documents')
            ->where('obligatoire', true)
            ->pluck('code');

        $accepted = VisaDocument::where('visa_application_id', $file->id)
            ->whereIn('statut', ['depose', 'valide'])
            ->pluck('type');

        $missing = $obligatory->diff($accepted)->values();

        return [
            'pieces_requises' => $obligatory->count(),
            'pieces_fournies' => $obligatory->intersect($accepted)->count(),
            'pieces_manquantes' => $missing->all(),
            'dossier_complet' => $missing->isEmpty(),
        ];
    }

    /**
     * The file, if this caller may act on it: a member of the employer
     * that filed it, or ANPE staff. §5.2 limits an employer to their own
     * records, and these are passports and criminal records.
     */
    private function authorizedFile(Request $request, string $reference): VisaApplication
    {
        $file = VisaApplication::where('reference', $reference)->firstOrFail();

        $user = $request->user();
        abort_if($user === null, 403, 'Acces refuse a ce dossier.');

        $isStaff = ! in_array($user->role, ['demandeur', 'employeur'], true);

        if ($isStaff) {
            return $file;
        }

        $owns = DB::table('employer_users')
            ->where('user_id', $user->id)
            ->where('employer_id', $file->employer_id)
            ->exists();

        abort_unless($owns, 403, 'Acces refuse a ce dossier.');

        return $file;
    }

    /** @return array<string, mixed> */
    private function present(VisaDocument $document): array
    {
        return [
            'id' => (string) $document->id,
            'type' => $document->type,
            'fichier' => $document->fichier,
            'statut' => $document->statut,
            'motif' => $document->motif ?? null,
            'date_depot' => $document->created_at?->toIso8601String(),
        ];
    }
}
