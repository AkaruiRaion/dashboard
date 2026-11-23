<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>КМПО · Производственные показатели</title>
    @vite('resources/js/dashboard.js')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
