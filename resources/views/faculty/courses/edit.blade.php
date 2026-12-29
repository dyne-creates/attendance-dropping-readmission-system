<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between gap-4">
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400 font-medium">
                    {{ $course->subject_code }} &bull; Section {{ $course->section }}
                </p>
                <h1 class="font-serif text-3xl font-normal text-gray-900 dark:text-gray-100 tracking-tight mt-0.5">
                    Edit class list
                </h1>
            </div>

            <div class="flex items-center gap-2">
                <form method="POST" action="{{ route('faculty.courses.archive', $course) }}"
                      data-confirm="Archive this class list? It will be hidden from active class lists, but its students and attendance history will be kept. You can restore it later.">
                    @csrf
                    <button type="submit"
                            class="btn btn-secondary btn-sm">
                        Archive class list
                    </button>
                </form>
            </div>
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

        <form method="POST" action="{{ route('faculty.courses.update', $course) }}">
            @csrf
            @method('PUT')
            @include('faculty.courses._form', [
                'course'      => $course,
                'schoolYears' => $schoolYears,
            ])
        </form>
    </div>
</x-app-layout>
