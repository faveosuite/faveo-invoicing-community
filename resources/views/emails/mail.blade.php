{{-- The built-in layout uses a fluid table with a fixed-width fallback for desktop Outlook. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('emails.partials.head')
</head>
<body style="margin:0;padding:0;background-color:{{ $theme['page'] }};-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="{{ $theme['page'] }}" style="width:100%;background-color:{{ $theme['page'] }};">
    <tr>
        <td class="outer" align="center" style="padding:48px 16px 36px;">
            <!--[if mso]><table role="presentation" width="608" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:608px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:{{ $theme['text'] }};">
                <tr>
                    <td class="inset card" bgcolor="{{ $theme['card'] }}" style="padding:38px 42px;background-color:{{ $theme['card'] }};border:1px solid {{ $theme['border'] }};border-radius:18px;font-size:16px;line-height:1.65;overflow-wrap:anywhere;text-align:start;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;">
                            <tr>
                                <td class="brand" style="padding-bottom:30px;">
                                    @if ($setting->logo)
                                        <img src="{{ $setting->logo }}" alt="{{ $setting->company ?: $setting->title }}" style="display:block;width:auto;height:auto;max-width:180px;max-height:38px;border:0;">
                                    @else
                                        <strong style="font-size:18px;color:{{ $theme['heading'] }};">{{ $setting->company ?: $setting->title }}</strong>
                                    @endif
                                </td>
                                @if ($toAdmin)
                                    <td class="brand" align="right" style="padding:0 0 30px 12px;font-size:12px;font-weight:600;line-height:1.4;color:{{ $theme['muted'] }};">{{ __('message.email_admin_notification') }}</td>
                                @endif
                            </tr>
                        </table>
                        {!! $body !!}
                    </td>
                </tr>
                <tr>
                    <td class="inset" style="padding:20px 42px 0;font-size:12px;line-height:1.7;color:{{ $theme['muted'] }};text-align:start;">
                        @if ($toAdmin)
                            {{ __('message.email_admin_footer', ['app' => $setting->title]) }}
                        @else
                            <strong>{{ $setting->company ?: $setting->title }}</strong>
                            @if ($setting->company_email || $setting->website || $phone)
                                <br>
                                @if ($setting->company_email)<a href="mailto:{{ $setting->company_email }}" style="color:{{ $theme['muted'] }};text-decoration:underline;">{{ $setting->company_email }}</a>@endif
                                @if ($setting->website)
                                    @if ($setting->company_email) &middot; @endif
                                    <a href="{{ $setting->website }}" style="color:{{ $theme['muted'] }};text-decoration:underline;">{{ preg_replace('#^https?://#', '', rtrim($setting->website, '/')) }}</a>
                                @endif
                                @if ($phone)
                                    @if ($setting->company_email || $setting->website) &middot; @endif
                                    {{ $phone }}
                                @endif
                            @endif
                        @endif
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
