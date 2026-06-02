<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Welcome to {{ $appName }}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#18181b;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 0;">
        <tr>
            <td align="center">
                <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.05);">
                    <tr>
                        <td style="padding:32px 32px 16px 32px;">
                            <h1 style="margin:0 0 8px 0;font-size:24px;font-weight:600;color:#18181b;">
                                Welcome to {{ $appName }}
                            </h1>
                            <p style="margin:0;color:#52525b;font-size:15px;line-height:1.5;">
                                Hi {{ $name }}, an account has been created for you.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:0 32px 24px 32px;">
                            <p style="margin:0 0 16px 0;color:#3f3f46;font-size:15px;line-height:1.5;">
                                Use the credentials below to sign in. We recommend changing your password after the first login.
                            </p>

                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fafafa;border:1px solid #e4e4e7;border-radius:6px;padding:16px;">
                                <tr>
                                    <td style="padding:8px 0;color:#71717a;font-size:13px;width:90px;">Email</td>
                                    <td style="padding:8px 0;color:#18181b;font-size:14px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;">
                                        {{ $email }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:8px 0;color:#71717a;font-size:13px;border-top:1px solid #e4e4e7;">Password</td>
                                    <td style="padding:8px 0;color:#18181b;font-size:14px;font-family:ui-monospace,'SF Mono',Menlo,Consolas,monospace;border-top:1px solid #e4e4e7;">
                                        {{ $password }}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:0 32px 32px 32px;" align="center">
                            <a href="{{ $loginUrl }}" style="display:inline-block;padding:12px 24px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;font-size:14px;font-weight:500;">
                                Sign in to {{ $appName }}
                            </a>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:16px 32px;background:#fafafa;border-top:1px solid #e4e4e7;">
                            <p style="margin:0;color:#71717a;font-size:12px;line-height:1.5;">
                                If you weren't expecting this email, you can safely ignore it. The link above goes to:
                                <span style="color:#3f3f46;">{{ $loginUrl }}</span>
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
