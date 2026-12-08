<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Profiles')</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; max-width: 1000px; margin: 2rem auto; padding: 0 1rem; color: #1a1a1a; }
        form { display: inline-block; margin: 0 1.5rem 1rem 0; }
        input, button { font: inherit; padding: .35rem .6rem; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border-bottom: 1px solid #ddd; padding: .5rem; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
        .status { background: #e7f5ea; padding: .5rem .75rem; }
        .error { color: #a40000; }
    </style>
</head>
<body>
    @yield('content')
</body>
</html>
