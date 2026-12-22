<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Batas permintaan per rute.
 *
 * Bawaan Laravel memakai satu penghitung per pengguna untuk semua rute yang memakai
 * throttle tanpa awalan, jadi polling lonceng, chat NOT, dan kalender ikut menghabiskan
 * jatah tombol lain seperti saring AI atau impor. Di sini setiap rute dan setiap batas
 * mendapat penghitung sendiri. Rute yang sudah memberi awalan sendiri, juga limiter
 * bernama, tetap berjalan seperti bawaan.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (func_num_args() === 3 && is_string($maxAttempts) && $this->limiter->limiter($maxAttempts) !== null) {
            return parent::handle($request, $next, $maxAttempts);
        }

        if ($prefix === '') {
            $route = $request->route();
            $name = $route?->getName() ?: $request->method().' '.($route?->uri() ?? $request->path());
            $prefix = 'r:'.$name.':'.$maxAttempts.':'.$decayMinutes.':';
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
    }
}
