@php
    $badgeFor = [
        'present' => 'badge-success',
        'late'    => 'badge-warning',
        'absent'  => 'badge-danger',
        'excused' => 'badge-neutral',
    ];

    $groups = $enrollments->groupBy(
        fn ($enrollment) => $enrollment->course->schoolYear->semester . ', ' . $enrollment->course->schoolYear->year_label
    );

    $activeCount = $enrollments->where('status', '!=', 'dropped')->count();
    $absenceTotal = (int) $enrollments->sum('absent_count');

    $summary = $enrollments->isEmpty()
        ? 'Class lists and attendance records appear here once you are enrolled.'
        : $activeCount . ' active ' . Str::plural('class list', $activeCount)
            . ', ' . $absenceTotal . ' ' . Str::plural('absence', $absenceTotal) . ' recorded';
@endphp

<x-app-layout>
    <x-slot name="header">
        <x-page-title title="My attendance" :description="$summary" />
    </x-slot>

    <div class="page">

        <x-flash-messages />

        @if ($needsStudentOnboarding && auth()->user()->policy_accepted_at)
            @include('components.student-onboarding-modal', ['guardian' => $guardian, 'student' => $student])
        @endif

        @forelse ($groups as $term => $items)
            <section @class(['mt-10' => ! $loop->first]) aria-labelledby="term-{{ $loop->index }}">

                <h2 id="term-{{ $loop->index }}" class="mb-3 text-base font-semibold">
                    {{ $term }}
                </h2>

                <div class="space-y-3">
                    @foreach ($items as $enrollment)
                        @php
                            $days = $enrollment->attendanceRecords->sortBy('session_date')->values();
                            $score = $enrollment->overall_score ?? 100.0;
                            $pillClass = $score >= 90 ? 'bb-pill-green' : ($score >= 80 ? 'bb-pill-lime' : ($score >= 70 ? 'bb-pill-yellow' : 'bb-pill-red'));
                            $scoreText = ($score == 100) ? '100%' : number_format($score, 2) . '%';
                            $latestDropReason = match ($enrollment->latest_drop?->drop_type) {
                                \App\Models\DroppingTransaction::TYPE_PERMANENT => 'Absence hours reached the permanent-drop threshold.',
                                \App\Models\DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL => 'The faculty member referred the case to OSA.',
                                \App\Models\DroppingTransaction::TYPE_WEEKLY_HOURS => 'The 3-consecutive or 5-accumulated absence threshold was reached.',
                                default => 'No dropping reason was recorded.',
                            };
                            $statusOutlineClass = $enrollment->status === 'dropped' || $enrollment->absence_warning === 'limit_reached'
                                ? 'ring-rose-500/60'
                                : (in_array($enrollment->absence_warning, ['approaching_limit', 'drop_eligible'], true)
                                    ? 'ring-amber-500/60'
                                    : 'ring-emerald-500/60');
                            $dropThresholdProgress = min(100, max(
                                ($enrollment->drop_cycle_absence_count / $enrollment->accumulated_drop_threshold_absences) * 100,
                                ($enrollment->consecutive_absences / $enrollment->consecutive_drop_threshold_absences) * 100,
                            ));
                            $dropThresholdProgressTone = $dropThresholdProgress >= 100
                                ? 'progress-bad'
                                : ($dropThresholdProgress >= 80 ? 'progress-warn' : '');
                        @endphp

                        <details @class(['card disclosure overflow-hidden ring-1 ring-inset', $statusOutlineClass])>

                            <summary class="p-5">
                                <div class="flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="font-semibold">{{ $enrollment->course->course_name }}</h3>

                                            <span class="bb-pill {{ $pillClass }}" title="Remaining allowable absence percentage">{{ $scoreText }}</span>

                                            @if ($enrollment->status === 'dropped')
                                                <span class="badge badge-neutral">Dropped</span>
                                                <span class="badge badge-neutral">{{ $enrollment->drop_count }} total drops</span>
                                                @if ($enrollment->latest_drop?->drop_type === \App\Models\DroppingTransaction::TYPE_PERMANENT)
                                                    <span class="badge badge-danger">Permanent-drop case · OSA may review readmission</span>
                                                @elseif ($enrollment->latest_drop?->drop_type === \App\Models\DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL)
                                                    <span class="badge badge-warning">Faculty referred you to OSA</span>
                                                @else
                                                    <span class="badge badge-warning">Referred to OSA for readmission review</span>
                                                @endif
                                            @endif
                                            @if ($enrollment->absence_warning === 'approaching_limit')
                                                <span class="badge badge-warning">Absence warning</span>
                                            @elseif ($enrollment->absence_warning === 'drop_eligible')
                                                <span class="badge badge-warning">Eligible for faculty referral to OSA</span>
                                            @elseif ($enrollment->absence_warning === 'limit_reached')
                                                <span class="badge badge-danger">Permanent-drop level reached</span>
                                            @endif
                                            @if ($enrollment->status === 'dropped')
                                                @if ($enrollment->latest_drop?->readmissionRequest)
                                                    <span class="badge badge-warning shrink-0">
                                                        Attempt {{ $enrollment->latest_drop->readmissionRequest->attempt_number }}:
                                                        {{ ucfirst(str_replace('_', ' ', $enrollment->latest_drop->readmissionRequest->outcome ?? $enrollment->latest_drop->readmissionRequest->status)) }}
                                                    </span>
                                                    @if ($enrollment->latest_drop->readmissionRequest->status === 'rejected'
                                                        && $enrollment->latest_drop->readmissionRequest->outcome === \App\Models\ReadmissionRequest::OUTCOME_NOT_EXCUSED)
                                                        <span class="muted text-xs">OSA marked this attempt not excused. Contact OSA for guidance.</span>
                                                    @elseif ($enrollment->latest_drop->readmissionRequest->status === 'rejected'
                                                        && $enrollment->latest_drop->readmissionRequest->outcome !== \App\Models\ReadmissionRequest::OUTCOME_REJECTED)
                                                        <a href="{{ route('student.readmissions.create', $enrollment) }}"
                                                           class="btn btn-primary btn-sm shrink-0">
                                                            Submit another attempt
                                                        </a>
                                                    @elseif ($enrollment->latest_drop->readmissionRequest->outcome === \App\Models\ReadmissionRequest::OUTCOME_REJECTED)
                                                        <span class="muted text-xs">OSA rejected readmission for this term.</span>
                                                    @endif
                                                @else
                                                    <a href="{{ route('student.readmissions.create', $enrollment) }}"
                                                       class="btn btn-primary btn-sm shrink-0">
                                                        Request readmission
                                                    </a>
                                                @endif
                                            @endif
                                        </div>

                                        <p class="muted mt-0.5 text-sm">
                                            {{ $enrollment->course->subject_code }}, section {{ $enrollment->course->section }}
                                        </p>
                                        @if ($enrollment->status === 'dropped')
                                            <p class="muted mt-2 text-sm">
                                                <span class="font-medium">Drop category:</span> {{ $latestDropReason }}
                                            </p>
                                            @if ($enrollment->latest_drop?->instructor_reason)
                                                <p class="muted mt-1 whitespace-pre-line text-sm">
                                                    <span class="font-medium">Reason for drop:</span>
                                                    {{ $enrollment->latest_drop->instructor_reason }}
                                                </p>
                                            @endif
                                        @endif
                                        @if ($enrollment->drop_count >= \App\Models\DroppingTransaction::OSA_OFFICE_NOTICE_FROM_DROP)
                                            <p class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200" role="status">
                                                This is drop number {{ $enrollment->drop_count }} in this class list. Please visit the OSA office for face-to-face guidance; OSA will handle the in-person steps.
                                            </p>
                                        @endif
                                    </div>

                                    <svg class="chevron muted mt-1 h-5 w-5 shrink-0" fill="none" stroke="currentColor"
                                         stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 9l6 6 6-6" />
                                    </svg>
                                </div>

                                @if ($enrollment->absence_warning === 'approaching_limit')
                                    <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200" role="status">
                                        Drop threshold progress: {{ number_format($enrollment->drop_cycle_absence_count, 2) }} of 5 accumulated absences;
                                        {{ $enrollment->consecutive_absences }} of 3 consecutive absences. Three late marks count as one accumulated absence.
                                        <div class="progress mt-3 h-2"
                                             role="progressbar"
                                             aria-label="Drop threshold progress"
                                             aria-valuemin="0"
                                             aria-valuemax="100"
                                             aria-valuenow="{{ round($dropThresholdProgress) }}">
                                            <div class="progress-bar {{ $dropThresholdProgressTone }}"
                                                 style="width: {{ $dropThresholdProgress }}%"></div>
                                        </div>
                                    </div>
                                @elseif ($enrollment->absence_warning === 'drop_eligible')
                                    <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200" role="status">
                                        At least one drop threshold has been met: {{ $enrollment->consecutive_absences }} consecutive absences;
                                        {{ number_format($enrollment->drop_cycle_absence_count, 2) }} accumulated absences (3 lates = 1 accumulated absence).
                                        Your faculty member may drop and refer you to OSA for readmission review.
                                        You will not be dropped automatically.
                                        <div class="progress mt-3 h-2"
                                             role="progressbar"
                                             aria-label="Drop threshold progress"
                                             aria-valuemin="0"
                                             aria-valuemax="100"
                                             aria-valuenow="{{ round($dropThresholdProgress) }}">
                                            <div class="progress-bar {{ $dropThresholdProgressTone }}"
                                                 style="width: {{ $dropThresholdProgress }}%"></div>
                                        </div>
                                    </div>
                                @elseif ($enrollment->absence_warning === 'limit_reached')
                                    <p class="alert alert-danger mt-4" role="alert">
                                        Permanent-drop level reached at 20% of semester hours:
                                        {{ number_format($enrollment->absence_hours, 2) }} of
                                        {{ number_format($enrollment->maximum_absence_hours, 2) }} allowable hours used
                                        (20% of hours per week × weeks per semester). Your faculty member may mark a permanent drop
                                        and refer you to OSA. OSA may still review and approve a readmission request.
                                        You will not be dropped automatically.
                                    </p>
                                @endif

                                @if ($enrollment->latest_drop?->readmissionRequest?->status === 'rejected'
                                    && $enrollment->latest_drop->readmissionRequest->rejection_reason)
                                    <p class="alert alert-warning mt-4 whitespace-pre-line" role="status">
                                        OSA feedback for attempt {{ $enrollment->latest_drop->readmissionRequest->attempt_number }}:
                                        {{ $enrollment->latest_drop->readmissionRequest->rejection_reason }}
                                    </p>
                                @endif

                                @if ($days->isNotEmpty())
                                    <div class="strip mt-4" role="img"
                                         aria-label="Attendance by class day: {{ $enrollment->present_count }} present, {{ $enrollment->late_count }} late, {{ $enrollment->absent_count }} absent">
                                        @foreach ($days as $day)
                                            <span class="tick tick-{{ $day->status }}" aria-hidden="true"
                                                  title="{{ $day->session_date->format('M j, Y') }}: {{ ucfirst($day->status) }}"></span>
                                        @endforeach
                                    </div>
                                @else
                                    <p class="muted mt-4 text-sm">No class days recorded yet.</p>
                                @endif

                                <x-attendance-counts
                                    class="mt-3"
                                    :total="$enrollment->attendance_records_count"
                                    :present="$enrollment->present_count"
                                    :late="$enrollment->late_count"
                                    :absent="$enrollment->absent_count"
                                    :excused="$enrollment->excused_count" />
                            </summary>

                            @if ($enrollment->drop_history->isNotEmpty())
                                <section class="space-y-4 border-t p-5" aria-labelledby="drop-history-{{ $enrollment->enrollment_id }}">
                                    <div>
                                        <h4 id="drop-history-{{ $enrollment->enrollment_id }}" class="font-semibold">
                                            Drop history
                                        </h4>
                                        <p class="muted mt-1 text-sm">
                                            Total drops: {{ $enrollment->drop_count }}
                                        </p>
                                    </div>

                                    <ol class="space-y-3">
                                        @foreach ($enrollment->drop_history as $drop)
                                            @php
                                                $latestReadmission = $drop->readmissionRequest;
                                                $dropReason = match ($drop->drop_type) {
                                                    \App\Models\DroppingTransaction::TYPE_PERMANENT => 'Absence hours reached the permanent-drop threshold.',
                                                    \App\Models\DroppingTransaction::TYPE_INSTRUCTOR_REFERRAL => 'The faculty member referred the case to OSA.',
                                                    default => 'The weekly absence-hours threshold was reached.',
                                                };
                                                [$readmissionStatus, $readmissionStatusClass] = match ($latestReadmission?->outcome) {
                                                    \App\Models\ReadmissionRequest::OUTCOME_EXCUSED => ['Excused', 'badge-success'],
                                                    \App\Models\ReadmissionRequest::OUTCOME_NOT_EXCUSED => ['Not excused', 'badge-warning'],
                                                    \App\Models\ReadmissionRequest::OUTCOME_REJECTED => ['Unexcused — rejected', 'badge-danger'],
                                                    \App\Models\ReadmissionRequest::OUTCOME_APPROVED => ['Approved', 'badge-success'],
                                                    default => match ($latestReadmission?->status) {
                                                        'pending' => ['Pending OSA review', 'badge-warning'],
                                                        'approved' => ['Approved', 'badge-success'],
                                                        'rejected' => ['Rejected', 'badge-danger'],
                                                        default => ['No request submitted', 'badge-neutral'],
                                                    },
                                                };
                                            @endphp

                                            <li class="rounded-lg border p-4">
                                                <div class="flex flex-wrap items-center justify-between gap-2">
                                                    <p class="font-medium">
                                                        Drop on {{ $drop->drop_date->format('M j, Y') }}
                                                    </p>
                                                    <span class="badge {{ $readmissionStatusClass }}">
                                                        {{ $readmissionStatus }}
                                                    </span>
                                                </div>

                                                <dl class="mt-3 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                                                    <div>
                                                        <dt class="field-label">Drop category</dt>
                                                        <dd class="mt-1">{{ $dropReason }}</dd>
                                                    </div>
                                                    <div>
                                                        <dt class="field-label">Absence hours at drop</dt>
                                                        <dd class="mt-1">{{ number_format((float) $drop->absence_hours_at_drop, 2) }} hours</dd>
                                                    </div>
                                                    @if ($drop->instructor_reason)
                                                        <div class="sm:col-span-2">
                                                            <dt class="field-label">Reason for drop</dt>
                                                            <dd class="mt-1 whitespace-pre-line">{{ $drop->instructor_reason }}</dd>
                                                        </div>
                                                    @endif
                                                    @if ($latestReadmission)
                                                        <div class="sm:col-span-2">
                                                            <dt class="field-label">Readmission attempt</dt>
                                                            <dd class="mt-1">
                                                                Attempt {{ $latestReadmission->attempt_number }}
                                                                @if ($latestReadmission->rejection_reason)
                                                                    <span class="muted">— {{ $latestReadmission->rejection_reason }}</span>
                                                                @endif
                                                            </dd>
                                                        </div>
                                                    @endif
                                                </dl>
                                            </li>
                                        @endforeach
                                    </ol>
                                </section>
                            @endif

                            <div class="overflow-x-auto border-t">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Class day</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Remarks</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @forelse ($days as $record)
                                            <tr>
                                                <td class="whitespace-nowrap">
                                                    {{ $record->session_date->format('l, M j, Y') }}
                                                </td>
                                                <td>
                                                    <span class="badge {{ $badgeFor[$record->status] ?? 'badge-neutral' }}">
                                                        {{ ucfirst($record->status) }}
                                                        @if ($record->status === 'absent' && $record->hours_absent !== null)
                                                            ({{ $record->hours_absent }} hrs)
                                                        @endif
                                                    </span>
                                                </td>
                                                <td class="muted">{{ $record->remarks ?? '—' }}</td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="3" class="muted py-8 text-center">No class days have been recorded.</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="card px-6 py-12 text-center">
                <p class="font-medium">You don’t have any class lists yet.</p>
                <p class="muted mt-1 text-sm">
                    Your class lists and attendance summaries will appear here when you’re enrolled.
                </p>
            </div>
        @endforelse

    </div>
</x-app-layout>
