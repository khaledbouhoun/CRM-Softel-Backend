<!DOCTYPE html>
<html lang="fr">

<body style="margin:0;padding:24px;background:#F8FAFC;font-family:Arial,sans-serif;color:#111111;line-height:1.6;">
  <div style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #E2E8F0;border-radius:12px;padding:28px;">
    <h2 style="margin:0 0 4px;color:#009EE0;">SOFTEL</h2>
    <p style="margin:0 0 20px;font-size:13px;color:#64748B;">CRM Softel</p>

    <p>Bonjour {{ $employee->name }},</p>
    <p>Voici votre code pour réinitialiser votre mot de passe du CRM&nbsp;:</p>
    <p style="font-size:30px;font-weight:bold;letter-spacing:8px;text-align:center;background:#F1F5F9;border-radius:8px;padding:14px 0;margin:18px 0;">{{ $code }}</p>
    <p style="font-size:14px;">Saisissez-le dans l'application CRM Softel. Il expire dans {{ $ttlMinutes }} minutes et ne peut être utilisé qu'une fois.</p>

    <hr style="border:none;border-top:1px solid #E2E8F0;margin:22px 0;">

    <p style="font-size:14px;">Hello {{ $employee->name }}, here is your CRM password reset code: <strong>{{ $code }}</strong>. Enter it in the CRM Softel app. It expires in {{ $ttlMinutes }} minutes and works only once.</p>

    <p style="font-size:12px;color:#64748B;margin-top:22px;">Si vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail&nbsp;: votre mot de passe reste inchangé. / If you did not ask for this, ignore this e-mail: your password is unchanged.</p>
  </div>
</body>

</html>
