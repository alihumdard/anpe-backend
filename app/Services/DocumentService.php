<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Generates the four document templates (T1-T4) as PDFs, each carrying a
 * verification QR code.
 *
 * The QR encodes a signed, opaque token resolved by the public verification
 * page. It carries no personal data, so scanning the paper document reveals
 * nothing beyond what the verification page chooses to show.
 */
class DocumentService
{
    /** Where generated PDFs live. Private disk: never served directly. */
    private const DISK = 'local';

    private const TEMPLATES = [
        'accuse_reception' => 'documents.accuse-reception',
        'autorisation_visa' => 'documents.autorisation-visa',
        'notification_rejet' => 'documents.notification-rejet',
        'carte_anpe' => 'documents.carte-anpe',
    ];

    /**
     * Mints a verification token.
     *
     * A short opaque random string, not an encrypted payload: 32 characters of
     * CSPRNG entropy (~165 bits) is unguessable, keeps the QR sparse enough to
     * scan from paper, and -- because it is resolved by a database lookup --
     * lets a document be revoked, which a self-describing token cannot.
     */
    public function mintToken(string $kind, int $id): string
    {
        unset($kind, $id);

        do {
            $token = Str::lower(Str::random(32));
        } while (DB::table('generated_documents')->where('qr_token', $token)->exists());

        return $token;
    }

    /** Resolves a token to its document, or null when unknown or revoked. */
    public function resolveToken(string $token): ?array
    {
        $row = DB::table('generated_documents')
            ->where('qr_token', $token)
            ->first(['type', 'reference', 'visa_application_id', 'genere_at']);

        if ($row === null) {
            return null;
        }

        return [
            'type' => $row->type,
            'reference' => $row->reference,
            'id' => (int) ($row->visa_application_id ?? 0),
            'genere_at' => $row->genere_at,
        ];
    }

    /** The verification URL a scanner opens. */
    public function verificationUrl(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/')
            . '/verification/' . rawurlencode($token);
    }

    /**
     * Returns the QR as an inline PNG data URI.
     *
     * PNG rather than SVG: DomPDF does not embed an SVG passed through an
     * <img> data URI, so an SVG QR vanishes from the output silently. The
     * matrix comes from BaconQrCode and is rasterised with gd, because this
     * deployment has gd but not imagick.
     */
    public function qrDataUri(string $token, int $modulePixels = 4, int $quietZone = 2): string
    {
        $matrix = (new \BaconQrCode\Encoder\Encoder())::encode(
            $this->verificationUrl($token),
            \BaconQrCode\Common\ErrorCorrectionLevel::M(),
            \BaconQrCode\Encoder\Encoder::DEFAULT_BYTE_MODE_ECODING,
        )->getMatrix();

        $modules = $matrix->getWidth();
        $side = ($modules + 2 * $quietZone) * $modulePixels;

        $image = imagecreatetruecolor($side, $side);
        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);
        imagefilledrectangle($image, 0, 0, $side - 1, $side - 1, $white);

        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) !== 1) {
                    continue;
                }
                $left = ($x + $quietZone) * $modulePixels;
                $top = ($y + $quietZone) * $modulePixels;
                imagefilledrectangle(
                    $image,
                    $left,
                    $top,
                    $left + $modulePixels - 1,
                    $top + $modulePixels - 1,
                    $black,
                );
            }
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,' . base64_encode($png);
    }

    /**
     * Renders a template to a PDF on the private disk and records it in
     * generated_documents. Returns the row's reference and path.
     *
     * @param  array<string, mixed>  $data
     * @return array{reference: string, chemin: string, qr_token: string}
     */
    /**
     * @param string|null $qrToken A token the caller already owns, printed
     *   instead of a fresh one. The ANPE card passes its own, so the QR on
     *   the paper resolves through the card — one token, and revoking the
     *   card revokes the printed copy with it.
     */
    public function generate(
        string $type,
        array $data,
        ?int $visaApplicationId = null,
        ?string $qrToken = null,
    ): array {
        if (! isset(self::TEMPLATES[$type])) {
            throw new \InvalidArgumentException("Type de document inconnu : {$type}.");
        }

        $reference = $this->nextReference($type);
        $token = $qrToken ?? $this->mintToken($type, $visaApplicationId ?? 0);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView(self::TEMPLATES[$type], [
            ...$data,
            'reference' => $reference,
            'qr' => $this->qrDataUri($token),
            'agence' => config('anpe.agence'),
            'genere_le' => now()->format('d/m/Y'),
        ])->setPaper('a4');

        // The reference carries slashes, which would nest directories, so
        // the stored filename uses a flattened form of it.
        $nom = str_replace('/', '-', $reference);
        $chemin = "documents/{$type}/{$nom}.pdf";
        Storage::disk(self::DISK)->put($chemin, $pdf->output());

        // updateOrInsert, keyed on the token: a caller printing with its own
        // token (the ANPE card) would otherwise collide with its last copy
        // on the unique index the second time it was downloaded.
        DB::table('generated_documents')->updateOrInsert([
            'qr_token' => $token,
        ], [
            'reference' => $reference,
            'visa_application_id' => $visaApplicationId,
            'type' => $type,
            'chemin' => $chemin,
            'genere_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['reference' => $reference, 'chemin' => $chemin, 'qr_token' => $token];
    }

    /** ANPE/<PREFIX>/<year>/<zero-padded sequence> — unique and sortable. */
    private function nextReference(string $type): string
    {
        $prefix = match ($type) {
            'accuse_reception' => 'AR',
            'autorisation_visa' => 'AV',
            'notification_rejet' => 'NR',
            'carte_anpe' => 'CA',
        };
        $year = now()->year;
        $stem = sprintf('ANPE/%s/%d/', $prefix, $year);

        // The highest number already issued, not how many rows there are.
        // Counting rows repeats a reference as soon as one is deleted: with
        // 00001 gone, eight cards numbered up to 00009 gave a count of 8 and
        // the next card collided with 00009, which is a unique column. The
        // number must only ever go up, so take it from the last reference.
        $highest = DB::table('generated_documents')
            ->where('type', $type)
            ->where('reference', 'like', $stem.'%')
            ->max('reference');

        $next = $highest === null
            ? 1
            : ((int) substr($highest, strlen($stem))) + 1;

        return $stem.sprintf('%05d', $next);
    }
}
