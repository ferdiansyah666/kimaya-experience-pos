<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title inertia>Kimaya POS</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" type="image/png" href="/favicon.png">
    <link rel="apple-touch-icon" href="/apple-touch-icon.png">
    @viteReactRefresh
    @vite(['resources/js/app.tsx'])
    @inertiaHead
</head>
<body class="font-sans antialiased {{ str_starts_with($page['component'] ?? '', 'Etalase/') ? 'tema-kimaya' : '' }}">
    {{-- tampil sebelum JavaScript siap; dihapus oleh Components/Memuat --}}
    <div id="muat-awal" class="muat" role="status" aria-label="Memuat halaman"><img src="/images/kimaya-mark.png" alt=""></div>
    @inertia
</body>
</html>
