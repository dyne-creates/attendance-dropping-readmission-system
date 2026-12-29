<x-app-layout>
    <x-slot name="header">
        <x-page-header
            eyebrow="Faculty"
            title="Class Lists"
            description="Choose a class list to open attendance or manage its schedule."
        >
            <x-slot name="actions">
                <button type="button" class="btn btn-secondary btn-sm"
                        @click="$dispatch('open-class-list-import')">
                    Import class list
                </button>
                <a href="{{ route('faculty.courses.create') }}" class="btn btn-primary btn-sm">Add class list</a>
            </x-slot>
        </x-page-header>
    </x-slot>

    <div class="mx-auto max-w-7xl space-y-4 px-4 py-8 sm:px-6 lg:px-8"
         x-data="{ showClassListImport: @js($errors->any()) }"
         @open-class-list-import.window="showClassListImport = true"
         @keydown.escape.window="showClassListImport = false">
        <x-flash-messages />

        @if ($errors->any())
            <div class="alert alert-warning" role="alert">
                <p class="font-semibold">The class list could not be imported:</p>
                <ul class="mt-1 list-inside list-disc text-xs font-normal">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @forelse ($courses as $course)
            <article class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="text-base font-semibold">{{ $course->subject_code }}</h2>
                        <span class="badge badge-neutral">Section {{ $course->section }}</span>
                    </div>
                    <p class="mt-1 text-sm muted">{{ $course->course_name }}</p>
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs muted">
                        <span>{{ $course->enrollments_count }} {{ Str::plural('student', $course->enrollments_count) }}</span>
                        <span>{{ $course->hours_per_week }} hours per week</span>
                        <span>
                            @forelse ($course->schedules as $schedule)
                                {{ $schedule->day_of_week }}
                                {{ Carbon\Carbon::parse($schedule->start_time)->format('g:i A') }}–{{ Carbon\Carbon::parse($schedule->end_time)->format('g:i A') }}@if (! $loop->last), @endif
                            @empty
                                Schedule not set
                            @endforelse
                        </span>
                    </div>
                </div>

                <div class="flex shrink-0 flex-col gap-3">
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('faculty.dashboard', ['course_id' => $course->course_id]) }}"
                           class="btn btn-secondary btn-sm"
                           aria-label="Open attendance for {{ $course->subject_code }} section {{ $course->section }}">Open attendance</a>
                        <a href="{{ route('faculty.courses.edit', $course) }}"
                           class="btn btn-secondary btn-sm"
                           aria-label="Edit class list {{ $course->subject_code }} section {{ $course->section }}">Edit class list</a>
                        <form method="POST" action="{{ route('faculty.courses.destroy', $course) }}"
                              data-confirm="Permanently delete {{ $course->subject_code }} section {{ $course->section }} and its enrollments? Student profiles will remain. Class lists with attendance or drop history cannot be deleted.">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger btn-sm"
                                    aria-label="Delete class list {{ $course->subject_code }} section {{ $course->section }}">
                                Delete class list
                            </button>
                        </form>
                    </div>
                </div>
            </article>
        @empty
            <section class="card space-y-3 p-8 text-center">
                <div>
                    <h2 class="font-semibold">No active class lists</h2>
                    <p class="mt-1 text-sm muted">Import a class list or add one to get started.</p>
                </div>
                <div class="flex justify-center gap-2">
                    <button type="button" class="btn btn-secondary"
                            @click="$dispatch('open-class-list-import')">
                        Import class list
                    </button>
                    <a href="{{ route('faculty.courses.create') }}" class="btn btn-primary">Add class list</a>
                </div>
            </section>
        @endforelse

        @if ($archivedCourses->isNotEmpty())
            <section class="space-y-3 pt-4">
                <div>
                    <h2 class="text-lg font-semibold">Archived classes</h2>
                    <p class="mt-1 text-sm muted">Archived class lists are hidden from attendance entry. Their records are kept and can be restored.</p>
                </div>

                @foreach ($archivedCourses as $course)
                    <article class="card flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-base font-semibold">{{ $course->subject_code }}</h3>
                                <span class="badge badge-neutral">Section {{ $course->section }}</span>
                                <span class="badge badge-warning">Archived</span>
                            </div>
                            <p class="mt-1 text-sm muted">{{ $course->course_name }}</p>
                            <p class="mt-2 text-xs muted">
                                {{ $course->enrollments_count }} {{ Str::plural('student record', $course->enrollments_count) }}
                                · {{ $course->schoolYear->semester }} {{ $course->schoolYear->year_label }}
                            </p>
                        </div>

                        <form method="POST" action="{{ route('faculty.courses.restore', $course) }}">
                            @csrf
                            <button type="submit" class="btn btn-secondary btn-sm">Restore class</button>
                        </form>
                    </article>
                @endforeach
            </section>
        @endif

        <div x-show="showClassListImport" x-cloak
             class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-4"
             role="presentation">
            <button type="button" class="modal-scrim absolute inset-0 cursor-default"
                    aria-label="Close class list import dialog"
                    @click="showClassListImport = false"></button>
            <section class="modal-panel relative w-full max-w-2xl overflow-hidden shadow-xl"
                     role="dialog" aria-modal="true" aria-labelledby="class-list-import-heading">
                <div class="card-header flex items-start justify-between gap-4">
                    <div>
                        <h2 id="class-list-import-heading" class="font-semibold">Import class list</h2>
                        <p class="muted mt-1 text-sm">Select up to 10 Blackboard class list workbooks (.xlsx).</p>
                    </div>
                    <button type="button" class="btn btn-ghost btn-sm" aria-label="Close dialog"
                            @click="showClassListImport = false">&times;</button>
                </div>

                <form method="POST" action="{{ route('faculty.courses.import.store') }}"
                      enctype="multipart/form-data" class="space-y-4 p-5">
                    @csrf
                    <div class="space-y-3 text-sm">
                        <p class="muted">
                            The first worksheet must contain class list and schedule details, plus student IDs,
                            names, programs, year levels, and email addresses. The import creates the course,
                            schedule, student profiles and accounts for new IDs, and enrollments. Imported students
                            can sign in with their University Google account. Existing students are matched by student ID.
                        </p>
                        <p class="text-xs muted">
                            Imported class lists default to 18 weeks per semester; you can update the course length when needed.
                        </p>
                    </div>

                    <div>
                        <label for="class-list-file" class="field-label">Blackboard class lists (.xlsx)</label>
                        <input id="class-list-file" name="files[]" type="file" accept=".xlsx" multiple
                               required class="field mt-1">
                    </div>

                    <div class="flex justify-end gap-2">
                        <button type="button" class="btn btn-secondary"
                                @click="showClassListImport = false">Cancel</button>
                        <button type="submit" class="btn btn-primary">Import class and students</button>
                    </div>
                </form>
            </section>
        </div>
    </div>
</x-app-layout>
