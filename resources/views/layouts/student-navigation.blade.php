{{-- Student navigation --}}
<x-app-nav
    :home="route('student.dashboard')"
    subtitle="Student portal"
    :links="[
        ['label' => 'Dashboard', 'route' => 'student.dashboard', 'group' => 'OVERVIEW'],
        ['label' => 'Readmission mail', 'route' => 'student.mail', 'active' => 'student.mail', 'group' => 'COMMUNICATION'],
    ]"
/>
