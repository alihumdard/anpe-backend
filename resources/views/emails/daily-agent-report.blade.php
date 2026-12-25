{{-- Plain tables and inline styles: mail clients support little else. --}}
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"></head>
<body style="margin:0;padding:24px;background:#f5f7f5;font-family:Arial,Helvetica,sans-serif;color:#1b1b1b;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width:720px;margin:0 auto;background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:22px 26px;border-bottom:2px solid #064d25;">
                <div style="font-size:15px;font-weight:bold;color:#064d25;">{{ $agence['sigle'] }}</div>
                <div style="font-size:11px;color:#666666;">{{ $agence['nom'] }}</div>
            </td>
        </tr>
        <tr>
            <td style="padding:26px;">
                <p style="margin:0 0 14px;font-size:14px;">Bonjour {{ $directeur }},</p>

                <p style="margin:0 0 18px;font-size:14px;line-height:1.6;">
                    Voici l'activité de vos agents pour la journée du
                    <strong>{{ $date }}</strong>.
                </p>

                <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:13px;">
                    <tr style="background:#f0f4f1;">
                        <th align="left" style="padding:8px 10px;border-bottom:2px solid #064d25;">Agent</th>
                        <th align="left" style="padding:8px 10px;border-bottom:2px solid #064d25;">Région</th>
                        <th align="right" style="padding:8px 10px;border-bottom:2px solid #064d25;">Comptes</th>
                        <th align="right" style="padding:8px 10px;border-bottom:2px solid #064d25;">Offres</th>
                        <th align="right" style="padding:8px 10px;border-bottom:2px solid #064d25;">Visas</th>
                        <th align="right" style="padding:8px 10px;border-bottom:2px solid #064d25;">Délai moyen</th>
                    </tr>
                    @foreach ($lignes as $ligne)
                        <tr>
                            <td style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">
                                {{ $ligne->name }}
                                <div style="font-size:11px;color:#777777;">{{ $ligne->role }}</div>
                            </td>
                            <td style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">
                                {{ $ligne->region ?? '—' }}
                            </td>
                            <td align="right" style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">{{ $ligne->comptes_valides }}</td>
                            <td align="right" style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">{{ $ligne->offres_validees }}</td>
                            <td align="right" style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">{{ $ligne->dossiers_traites }}</td>
                            <td align="right" style="padding:8px 10px;border-bottom:1px solid #e6e6e6;">{{ $ligne->delai_moyen ?? '—' }}</td>
                        </tr>
                    @endforeach
                </table>

                <p style="margin:18px 0 0;font-size:12px;color:#666666;line-height:1.6;">
                    Ce rapport est également consultable à l'écran, dans l'espace de
                    supervision.
                </p>
            </td>
        </tr>
        <tr>
            <td style="padding:16px 26px;border-top:1px solid #e6e6e6;font-size:11px;color:#888888;">
                {{ $agence['nom'] }}
            </td>
        </tr>
    </table>
</body>
</html>
