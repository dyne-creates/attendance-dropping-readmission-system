{{-- OSA staff navigation --}}
<x-app-nav
    :home="route('osa.dashboard')"
    subtitle="OSA management"
    :links="[
        ['label' => 'Dashboard',            'route' => 'osa.dashboard'],
        ['label' => 'Readmissions',         'route' => 'osa.readmissions',         'active' => 'osa.readmissions*'],
        ['label' => 'Drop records',         'route' => 'osa.archive.drops'],
        ['label' => 'Readmission archive',  'route' => 'osa.archive.readmissions'],
        ['label' => 'Reports',              'route' => 'osa.reports',              'active' => 'osa.reports*'],
    ]"
/>
