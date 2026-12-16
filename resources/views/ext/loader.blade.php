{{-- V2Board extension layer loader. $extMode = 'admin' | 'user'. Include BEFORE the umi.js bundles. --}}
@php
    $extMode = $extMode ?? 'user';
    $extVersion = $version ?? '';
    $extModules = glob(public_path('assets/ext/' . $extMode . '/*.js')) ?: [];
    sort($extModules);
    $extApiBase = $extMode === 'admin'
        ? '/api/v1/' . config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))))
        : '/api/v1';
@endphp
<link rel="stylesheet" href="/assets/ext/ext-core.css?v={{ $extVersion }}">
<script>window.V2ExtConfig = {!! json_encode([
    'mode' => $extMode,
    'apiBase' => $extApiBase,
    'publicConfig' => \App\Utils\ExtConfig::publicConfig($extMode),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!};</script>
<script src="/assets/ext/ext-core.js?v={{ $extVersion }}"></script>
@foreach ($extModules as $extModule)
<script src="/assets/ext/{{ $extMode }}/{{ basename($extModule) }}?v={{ $extVersion }}&m={{ filemtime($extModule) }}"></script>
@endforeach
