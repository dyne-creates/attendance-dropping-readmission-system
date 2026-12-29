<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-xs text-gray-500 dark:text-gray-400 font-medium">Faculty portal</p>
            <h1 class="font-serif text-3xl font-normal text-gray-900 dark:text-gray-100 tracking-tight mt-0.5">
                Add class list
            </h1>
        </div>
    </x-slot>

    <div class="page">
        <x-flash-messages />

        @if ($errors->any())
            <div class="alert alert-warning mb-4" role="alert">
                <p class="font-semibold">Please fix the following errors:</p>
                <ul class="mt-1 list-inside list-disc text-xs font-normal">
                    @foreach ($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('faculty.courses.store') }}">
            @csrf
            @include('faculty.courses._form', [
                'course'      => null,
                'schoolYears' => $schoolYears,
            ])
        </form>
    </div>
</x-app-layout>
