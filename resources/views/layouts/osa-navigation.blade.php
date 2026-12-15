{{-- OSA staff navigation --}}
<x-app-nav
    :home="route('osa.dashboard')"
    subtitle="OSA management"
    :links="[
        ['label' => 'Dashboard',            'route' => 'osa.dashboard',            'group' => 'OVERVIEW'],
        ['label' => 'Readmissions',         'route' => 'osa.readmissions',         'active' => 'osa.readmissions*', 'group' => 'CASES'],
        ['label' => 'Drop records',         'route' => 'osa.archive.drops',        'group' => 'CASES'],
        ['label' => 'Readmission archive',  'route' => 'osa.archive.readmissions', 'group' => 'CASES'],
        ['label' => 'Reports',              'route' => 'osa.reports',              'active' => 'osa.reports*',      'group' => 'INSIGHTS'],
    ]"
/>
