{{-- Shared by the built-in layout and custom layouts: the message blocks (details tables, lists) are styled here. --}}
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="{{ $theme['scheme'] }}">
<meta name="supported-color-schemes" content="{{ $theme['scheme'] }}">
<title>{{ $title ?: $setting->title }}</title>
<style>
    a { color: {{ $theme['link'] }}; }
    p { margin: 0 0 16px; }
    h2 { margin: 26px 0 8px; color: {{ $theme['heading'] }}; font-size: 17px; line-height: 1.4; }
    ul { margin: 0 0 16px; padding-inline-start: 22px; }
    li { margin-bottom: 5px; }
    .details th, .details td { padding: 10px 14px; border-bottom: 1px solid {{ $theme['line'] }}; text-align: start; vertical-align: top; font-size: 14px; overflow-wrap: anywhere; }
    .details th { color: {{ $theme['muted'] }}; font-weight: 600; }
    .details th[scope=row] { width: 38%; }
    .details thead th { background: {{ $theme['head'] }}; }
    .details tr:last-child th, .details tr:last-child td { border-bottom: 0; }
    @media screen and (max-width: 600px) {
        .outer { padding: 20px 12px 28px !important; }
        .inset { padding-left: 22px !important; padding-right: 22px !important; }
        .card { padding-top: 28px !important; padding-bottom: 28px !important; }
        .brand { padding-bottom: 25px !important; }
        .headline { font-size: 25px !important; margin-bottom: 18px !important; }
        .details th, .details td { padding: 9px 8px !important; }
    }
</style>
