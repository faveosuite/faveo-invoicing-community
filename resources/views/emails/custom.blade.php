{{-- An admin's custom layout without its own html tag: give it a proper document, so the message blocks are styled. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('emails.partials.head')
</head>
<body style="margin:0;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;">
{!! $html !!}
</body>
</html>
