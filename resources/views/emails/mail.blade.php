{{-- The built-in layout of every email (App\Services\EmailLayout). Email apps are not browsers:
     tables and inline styles only, 600px wide. $body is the template's message, already filled in. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <style>
        a { color: {{ $color }}; }
        p { margin: 0 0 16px; }
        .details th, .details td { padding: 8px 0; border-bottom: 1px solid #e5e7eb; text-align: left; vertical-align: top; font-size: 14px; }
        .details th { color: #6b7280; font-weight: normal; width: 40%; padding-right: 12px; }
        @media (max-width: 620px) { .card { padding: 24px !important; } }
    </style>
</head>
<body style="margin:0;padding:0;background:#f4f5f7;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;">
    <tr>
        <td align="center" style="padding:32px 12px;">
            <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.6;color:#1f2937;">
                <tr>
                    <td class="card" style="background:#ffffff;border-top:4px solid {{ $color }};border-radius:6px;padding:32px 40px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
                            <tr>
                                <td style="padding-bottom:24px;">
                                    @if ($setting->logo)
                                        <img src="{{ $setting->logo }}" alt="{{ $setting->company }}" height="40" style="height:40px;width:auto;border:0;display:block;">
                                    @else
                                        <strong style="font-size:18px;">{{ $setting->company ?: $setting->title }}</strong>
                                    @endif
                                </td>
                                @if ($toAdmin)
                                    <td align="right" style="padding-bottom:24px;font-size:12px;color:#6b7280;">{{ __('message.email_admin_notification') }}</td>
                                @endif
                            </tr>
                        </table>
                        {!! $body !!}
                    </td>
                </tr>
                <tr>
                    <td style="padding:20px 40px;font-size:12px;line-height:1.6;color:#6b7280;text-align:center;">
                        @if ($toAdmin)
                            {{ __('message.email_admin_footer', ['app' => $setting->title]) }}
                        @else
                            <strong>{{ $setting->company }}</strong><br>
                            @if ($setting->company_email)<a href="mailto:{{ $setting->company_email }}" style="color:#6b7280;">{{ $setting->company_email }}</a>@endif
                            @if ($setting->website) &middot; <a href="{{ $setting->website }}" style="color:#6b7280;">{{ preg_replace('#^https?://#', '', rtrim($setting->website, '/')) }}</a>@endif
                            @if ($phone) &middot; {{ $phone }}@endif
                            <br>{{ __('message.email_automated_footer') }}
                        @endif
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
