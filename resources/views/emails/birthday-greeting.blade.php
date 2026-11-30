<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Selamat Ulang Tahun</title>
</head>
<body style="margin:0; padding:0; background-color:#F4F6F9; font-family:Roboto, 'Segoe UI', Arial, sans-serif; color:#0F172A;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#F4F6F9; padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px; background-color:#FFFFFF; border:1px solid #E2E8F0; border-radius:14px; overflow:hidden;">
          <tr>
            <td style="background-color:#1E3A8A; padding:28px 24px; text-align:center;">
              <p style="margin:0; font-size:12px; font-weight:600; letter-spacing:0.6px; color:#BFDBFE; text-transform:uppercase;">
                HomPim Play · CV. 3 Detik
              </p>
              <h1 style="margin:10px 0 0; font-size:24px; font-weight:700; color:#FFFFFF; line-height:1.3;">
                Selamat Ulang Tahun, {{ $employeeName }}!
              </h1>
            </td>
          </tr>
          <tr>
            <td style="padding:28px 24px;">
              <p style="margin:0 0 14px; font-size:15px; line-height:1.65; color:#1E293B;">
                Halo <strong>{{ $employeeName }}</strong>,
              </p>
              <p style="margin:0 0 14px; font-size:15px; line-height:1.65; color:#334155;">
                Segenap keluarga besar <strong>HomPim Play (CV. 3 Detik)</strong> mengucapkan selamat ulang tahun untuk Anda pada hari istimewa ini.
              </p>
              <p style="margin:0 0 20px; font-size:15px; line-height:1.65; color:#334155;">
                Semoga selalu diberikan kesehatan, kebahagiaan, kelancaran rezeki, serta kesuksesan dalam setiap langkah dan karya bersama tim. Terima kasih atas dedikasi dan kontribusi terbaik Anda selama ini.
              </p>
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#EFF6FF; border:1px solid #BFDBFE; border-radius:10px;">
                <tr>
                  <td style="padding:14px 16px; font-size:13px; line-height:1.5; color:#1E40AF;">
                    Salam hangat,<br />
                    <strong>Tim HRD &amp; Nova HRIS · HomPim Play</strong>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          <tr>
            <td style="padding:16px 24px; border-top:1px solid #E2E8F0; text-align:center; font-size:12px; color:#64748B;">
              Email ini dikirim otomatis oleh sistem HRIS HomPim Play pada {{ $dateLabel }}.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
