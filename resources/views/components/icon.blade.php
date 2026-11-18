@props(['name', 'size' => 24])
<svg xmlns="http://www.w3.org/2000/svg" width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
@switch($name)
@case('lock-keyhole')<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/><circle cx="12" cy="16" r="1"/><path d="M12 17v2"/>@break
@case('user-plus')<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M20 8v6m3-3h-6"/>@break
@case('eye')<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7S2 12 2 12"/><circle cx="12" cy="12" r="3"/>@break
@case('eye-off')<path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8M9.9 5.2A11 11 0 0 1 12 5c7 0 10 7 10 7a16 16 0 0 1-3 4M6.6 6.6A17 17 0 0 0 2 12s3 7 10 7a12 12 0 0 0 5.4-1.4"/>@break
@case('shield-check')<path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11"/><path d="m9 12 2 2 4-4"/>@break
@case('arrow-right')<path d="M5 12h14m-7-7 7 7-7 7"/>@break
@case('arrow-left')<path d="M19 12H5m7 7-7-7 7-7"/>@break
@case('x')<path d="m18 6-12 12M6 6l12 12"/>@break
@endswitch
</svg>
