{{-- Faculty navigation --}}
<x-app-nav
    :home="route('faculty.dashboard')"
    subtitle="Faculty portal"
    :links="[
        ['label' => 'Attendance', 'route' => 'faculty.dashboard', 'group' => 'OVERVIEW'],
        ['label' => 'Class Lists', 'route' => 'faculty.subjects', 'active' => 'faculty.subjects', 'group' => 'CLASSES'],
    ]"
/>
