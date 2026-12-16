<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JobSeeker;
use App\Models\SeekerDocument;
use App\Services\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * S09 — the supporting documents a job seeker files.
 *
 * Uploads are kept on the private disk, never under public/, because they
 * hold identity papers and diplomas. They are read back through `download`,
 * which checks the caller first.
 */
class SeekerDocumentController extends Controller
{
    /** The document types the agency accepts, per §7.1. */
    private const TYPES = ['piece_identite', 'diplome', 'photo_identite', 'cv', 'autre'];

    private const DISK = 'local';

    public function index(Request $request, string $identifier): JsonResponse
    {
        $seeker = $this->authorizedSeeker($request, $identifier);

        return response()->json([
            'data' => SeekerDocument::where('job_seeker_id', $seeker->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (SeekerDocument $d) => $this->present($d))
                ->all(),
        ]);
    }

    public function store(Request $request, string $identifier): JsonResponse
    {
        $seeker = $this->authorizedSeeker($request, $identifier);

        $request->validate([
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'fichier' => ['required', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
        ]);

        $file = $request->file('fichier');

        $path = $file->store("seeker-documents/{$seeker->identifiant_anpe}", self::DISK);

        // One document per type: filing a new identity paper replaces the old
        // one rather than leaving the counsellor two to choose between.
        $existing = SeekerDocument::where('job_seeker_id', $seeker->id)
            ->where('type', $request->string('type')->value())
            ->first();

        if ($existing !== null) {
            Storage::disk(self::DISK)->delete($existing->chemin);
        }

        $document = SeekerDocument::updateOrCreate(
            ['job_seeker_id' => $seeker->id, 'type' => $request->string('type')->value()],
            [
                'fichier' => $file->getClientOriginalName(),
                'chemin' => $path,
                'taille_ko' => (int) ceil($file->getSize() / 1024),
                // A re-filed document goes back to the counsellor's queue.
                'statut' => 'en_attente',
                'motif' => null,
            ]
        );

        return response()->json(['data' => $this->present($document)], 201);
    }

    public function destroy(Request $request, string $identifier, string $id): JsonResponse
    {
        $seeker = $this->authorizedSeeker($request, $identifier);

        $document = SeekerDocument::where('job_seeker_id', $seeker->id)
            ->where('id', $id)
            ->firstOrFail();

        Storage::disk(self::DISK)->delete($document->chemin);
        $document->delete();

        return response()->json(null, 204);
    }

    /**
     * A counsellor accepts or refuses a filed document.
     *
     * The seeker files it; only staff rule on it — a holder marking
     * their own papers verified would make the status meaningless. A
     * refusal carries its reason, as every refusal on the platform
     * does, because the seeker is told it and has to act on it.
     */
    public function decide(Request $request, string $identifier, string $id): JsonResponse
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        $user = $request->user();
        abort_if(
            $user === null || in_array($user->role, ['demandeur', 'employeur'], true),
            403,
            "Seul un agent de l'ANPE peut statuer sur une piece.",
        );

        $data = $request->validate([
            'statut' => ['required', 'string', 'in:verifie,rejete'],
            'motif' => ['required_if:statut,rejete', 'nullable', 'string', 'max:1000'],
        ]);

        $document = SeekerDocument::where('job_seeker_id', $seeker->id)
            ->where('id', $id)
            ->firstOrFail();

        $before = $document->statut;

        $document->update([
            'statut' => $data['statut'],
            // The reason belongs to a refusal; accepting clears the one
            // a previous refusal left behind.
            'motif' => $data['statut'] === 'rejete' ? $data['motif'] : null,
        ]);

        AuditTrail::record(
            $request,
            action: 'document.' . $data['statut'],
            module: 'identite',
            entite: $seeker->identifiant_anpe . '/' . $document->type,
            avant: ['statut' => $before],
            apres: [
                'statut' => $data['statut'],
                'motif' => $data['motif'] ?? null,
            ],
            criticite: $data['statut'] === 'rejete'
                ? AuditTrail::MEDIUM
                : AuditTrail::LOW,
        );

        return response()->json(['data' => $this->present($document->fresh())]);
    }

    /** Streams the stored file back to a caller allowed to see it. */
    public function download(Request $request, string $identifier, string $id)
    {
        $seeker = $this->authorizedSeeker($request, $identifier);

        $document = SeekerDocument::where('job_seeker_id', $seeker->id)
            ->where('id', $id)
            ->firstOrFail();

        abort_unless(Storage::disk(self::DISK)->exists($document->chemin), 404,
            'Fichier introuvable.');

        return Storage::disk(self::DISK)->download($document->chemin, $document->fichier);
    }

    /**
     * The seeker, if this caller may act on their file: the seeker themselves,
     * or a staff member (a seeker has no `region_id` of their own on the user
     * record, so staff are told apart by role).
     */
    private function authorizedSeeker(Request $request, string $identifier): JobSeeker
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        $user = $request->user();
        $isOwner = $seeker->user_id === $user?->id;
        $isStaff = $user !== null && ! in_array($user->role, ['demandeur', 'employeur'], true);

        abort_unless($isOwner || $isStaff, 403, 'Acces refuse a ce dossier.');

        return $seeker;
    }

    /** @return array<string, mixed> */
    private function present(SeekerDocument $document): array
    {
        return [
            'id' => (string) $document->id,
            'type' => $document->type,
            'fichier' => $document->fichier,
            'date_ajout' => $document->created_at?->toIso8601String(),
            'statut' => $document->statut,
            // Why a document was refused, so the seeker knows what to
            // put right rather than filing the same paper again.
            'motif' => $document->motif,
            'taille_ko' => (int) $document->taille_ko,
        ];
    }
}
