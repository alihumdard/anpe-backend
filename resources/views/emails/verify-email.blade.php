{{-- Plain tables and inline styles: mail clients support little else. --}}
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"></head>
<body style="margin:0;padding:24px;background:#f5f7f5;font-family:Arial,Helvetica,sans-serif;color:#1b1b1b;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:22px 26px;border-bottom:2px solid #064d25;">
                <div style="font-size:15px;font-weight:bold;color:#064d25;">{{ $agence['sigle'] }}</div>
                <div style="font-size:11px;color:#666666;">{{ $agence['nom'] }}</div>
            </td>
        </tr>
        <tr>
            <td style="padding:26px;">
                <p style="margin:0 0 14px;font-size:14px;">Bonjour {{ $nom }},</p>

                <p style="margin:0 0 14px;font-size:14px;line-height:1.6;">
                    Votre compte a bien été créé. Confirmez votre adresse e-mail pour
                    que votre dossier soit transmis à un conseiller de l'ANPE.
                </p>

                <p style="margin:0 0 18px;">
                    <a href="{{ $lien }}"
                       style="display:inline-block;background:#f28c18;color:#ffffff;text-decoration:none;padding:11px 20px;border-radius:6px;font-size:14px;font-weight:bold;">
                        Confirmer mon adresse
                    </a>
                </p>

                <p style="margin:0 0 14px;font-size:12px;color:#666666;line-height:1.6;">
                    Ce lien est valable {{ $validiteHeures }} heures et ne peut être utilisé qu'une seule fois.
                    Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :<br>
                    <span style="color:#064d25;word-break:break-all;">{{ $lien }}</span>
                </p>

                <p style="margin:0;font-size:12px;color:#666666;">
                    Si vous n'êtes pas à l'origine de cette inscription, ignorez ce message.
                </p>
            </td>
        </tr>
        <tr>
            <td style="padding:16px 26px;border-top:1px solid #e2e2e2;font-size:11px;color:#777777;">
                {{ $agence['nom'] }} — {{ $agence['adresse'] }}
            </td>
        </tr>
    </table>
</body>
</html>
