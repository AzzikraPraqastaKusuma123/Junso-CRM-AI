{{-- GA4 & Meta Pixel — hanya dirender bila ID diisi. Sumber: Pengaturan admin
     (tabel settings) dengan fallback ke config/store.php → env. --}}
@php
    $settings = app(\App\Services\SettingsService::class);
    $ga4 = $settings->get('analytics_ga4_id');
    $pixel = $settings->get('analytics_meta_pixel_id');
@endphp

@if ($ga4)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $ga4 }}" @if (! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif></script>
    <script @if (! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        window.dataLayer = window.dataLayer || [];
        function gtag(){dataLayer.push(arguments);}
        gtag('js', new Date());
        gtag('config', '{{ $ga4 }}');
    </script>
@endif

@if ($pixel)
    <script @if (! empty($cspNonce)) nonce="{{ $cspNonce }}" @endif>
        !function(f,b,e,v,n,t,s)
        {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
        n.callMethod.apply(n,arguments):n.queue.push(arguments)};
        if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
        n.queue=[];t=b.createElement(e);t.async=!0;
        t.src=v;s=b.getElementsByTagName(e)[0];
        s.parentNode.insertBefore(t,s)}(window, document,'script',
        'https://connect.facebook.net/en_US/fbevents.js');
        fbq('init', '{{ $pixel }}');
        fbq('track', 'PageView');
    </script>
    <noscript><img height="1" width="1" style="display:none"
        src="https://www.facebook.com/tr?id={{ $pixel }}&ev=PageView&noscript=1"/></noscript>
@endif
