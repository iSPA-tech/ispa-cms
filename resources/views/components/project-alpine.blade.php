{{-- Alpine for a project that ships its own Alpine build in projects/<Project>/dev/app.js (Alpine with the iSPA
     Element plugin). Include it after the shared @vite scripts, so their alpine:init listeners are registered before
     Alpine starts. When the build has no such script (built for another project), the shared Alpine runs instead and
     the page keeps working. --}}
@php
    $projectAlpineScript = 'projects/' . $project . '/dev/app.js';
    $projectAlpineManifest = public_path('build/manifest.json');
    $projectAlpineBuilt = is_file(public_path('hot'))
        || (is_file($projectAlpineManifest)
            && array_key_exists($projectAlpineScript, (array) json_decode((string) file_get_contents($projectAlpineManifest), true)));
@endphp
@if ($projectAlpineBuilt)
    @vite([$projectAlpineScript])
@else
    <script defer src="{{ asset('js/alpine.min.js') }}"></script>
@endif
