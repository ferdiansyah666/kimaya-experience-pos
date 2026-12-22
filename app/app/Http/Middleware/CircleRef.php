<?php

namespace App\Http\Middleware;

use App\Support\Circle;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

// Kode Circle dari link ?ref=KODE di etalase. Kode yang sah diingat browser di cookie (lamanya = Setting circle.ref_days, bawaan 40 hari);
// link terbaru menggantikan kode lama. Cookie hanya "ingatan": setiap request kode dinilai ulang ke database, jadi anggota yang ditangguhkan
// langsung berhenti berlaku, dan kode palsu di cookie tidak berguna.
// Hasilnya ditaruh di $request->attributes['circle'] = ['code', 'status'] (status: aktif | nonaktif | sendiri) dan dibagikan ke halaman lewat HandleInertiaRequests.
class CircleRef
{
    public const COOKIE = 'circle_ref';

    public function handle(Request $request, Closure $next)
    {
        // hanya GET yang membaca ?ref=; kode disaring ke huruf dan angka supaya aman dipakai di mana pun
        $baru = $request->isMethod('GET') ? strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->query('ref', '')), 0, 12)) : '';
        $kode = $baru !== '' ? $baru : strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $request->cookie(self::COOKIE, '')), 0, 12));

        if ($kode !== '') {
            [$a, $alasan] = Circle::untukPembeli($kode, $request->session()->get('member_customer_id'));
            $status = $a ? ($alasan === 'sendiri' ? 'sendiri' : 'aktif') : 'nonaktif';
            if ($status === 'aktif' && $baru !== '') {
                Cookie::queue(self::COOKIE, $a->code, (int) Circle::atur()['ref_days'] * 1440);   // menit
            }
            if ($status === 'nonaktif' && $baru === '') {
                Cookie::queue(Cookie::forget(self::COOKIE));   // cookie lama yang sudah tidak berlaku: dilupakan, tanpa banner
            } else {
                $request->attributes->set('circle', ['code' => $kode, 'status' => $status]);
            }
        }

        return $next($request);
    }
}
