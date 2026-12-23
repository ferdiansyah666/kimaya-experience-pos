<?php

namespace App\Support;

use Illuminate\Http\Request;

// Alamat etalase publik. ETALASE_HOST diisi: etalase hidup di akarnya sendiri (order.kimayaexperience.com/produk/3),
// halaman staf hanya di domain lain. Kosong (lokal): etalase di /home pada domain aplikasi.
class Etalase
{
    public static function host(): ?string
    {
        return strtolower((string) config('app.etalase_host')) ?: null;
    }

    // Awalan alamat untuk tautan di halaman etalase: '' di domain order, '/home' selain itu
    public static function base(?Request $request = null): string
    {
        $host = self::host();

        return $host && ($request ?? request())->getHost() === $host ? '' : '/home';
    }

    // Alamat absolut etalase untuk pesan WA: selalu domain order bila diatur. $path diawali '/' atau '?'
    public static function url(string $path = '/'): string
    {
        if ($host = self::host()) {
            return (parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'https').'://'.$host.($path[0] === '?' ? '/' : '').$path;
        }

        return url('/home'.($path === '/' ? '' : $path));
    }
}
