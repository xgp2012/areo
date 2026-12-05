<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- 站点图标与配色由后台「站点设置」决定，读的是同一份 Branding --}}
    <meta name="theme-color" content="{{ \App\Support\Branding::metaColor() }}">
    <link rel="icon" href="{{ \App\Support\Branding::faviconUrl() }}">
    <title inertia>{{ \App\Support\Branding::name() }}</title>

    @routes
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{--
        配色预设覆盖 `@theme` 里的同名令牌。这一块必须排在 @vite 之后：
        同优先级下按源码顺序生效，放前面就会被打包样式盖回去。
    --}}
    <style>
        :root {
        @foreach (\App\Support\Branding::cssVariables() as $token => $value)
            {{ $token }}: {{ $value }};
        @endforeach
        }
    </style>

    @inertiaHead
</head>
<body class="h-full antialiased">
    @inertia
</body>
</html>
