<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The journal of §5.3 — traceability, security and compliance.
 *
 * Five controllers wrote this insert out by hand, fourteen lines each,
 * and the ones that did not write it simply recorded nothing: creating
 * a staff account, issuing its activation code and changing a reference
 * list all went unrecorded, which are among the few actions on the
 * platform that only an administrator can take.
 *
 * Who did it is read from the request, so a caller passes only what the
 * entry is about.
 */
class AuditTrail
{
    /** How much an action matters when the log is filtered by severity. */
    public const LOW = 'faible';

    public const MEDIUM = 'moyenne';

    public const HIGH = 'elevee';

    public static function record(
        Request $request,
        string $action,
        string $module,
        ?string $entite = null,
        ?array $avant = null,
        ?array $apres = null,
        string $criticite = self::LOW,
        string $resultat = 'succes',
    ): void {
        DB::table('audit_logs')->insert([
            'user_id' => $request->user()?->id,
            'utilisateur' => $request->user()?->name,
            'role' => $request->user()?->role,
            'action' => $action,
            'module' => $module,
            'entite' => $entite,
            'valeurs_avant' => $avant === null ? null : json_encode($avant),
            'valeurs_apres' => $apres === null ? null : json_encode($apres),
            'adresse_ip' => $request->ip(),
            'criticite' => $criticite,
            'resultat' => $resultat,
            'effectue_at' => now(),
            'created_at' => now(),
        ]);
    }
}
