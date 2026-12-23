<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Converza - CRM & WhatsApp Chatbot Platform">

    <!-- Meta (Facebook) domain verification -->
    <meta name="facebook-domain-verification" content="axfatuq6t839t9xz215b55y7cxo62l">

    <title inertia>{{ config('app.name', 'Converza') }}</title>

    <!-- Favicon. El ?v= es para que el navegador suelte el ícono viejo (lo guarda
         aparte y por mucho tiempo): súbelo cada vez que cambie el logo, también en
         el apple-touch-icon de abajo, en manifest.json y en sw.js. -->
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}?v=2">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}?v=2">
    <meta name="theme-color" content="#00a884">

    <!-- App instalable (Android / PC / iPhone). El manifest convierte el "Agregar a
         pantalla de inicio" en una app de verdad, y en iPhone es requisito para
         las notificaciones push. Ver resources/js/push.js. -->
    <link rel="manifest" href="/manifest.json">
    <!-- iOS no acepta SVG como ícono: sin este PNG el acceso directo sale con
         una captura de la página. -->
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png?v=2">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Converza">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">

    <!-- Scripts -->
    @routes
    @vite(['resources/css/app.css', 'resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
    @inertiaHead
</head>

<body class="font-sans antialiased">
    @inertia
</body>

</html>