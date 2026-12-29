<?php

namespace App\Http\Controllers\OsaStaff;

use App\Http\Controllers\Controller;
use App\Models\DroppingTransaction;
use App\Models\ReadmissionRequest;
use App\Models\SchoolYear;
use App\Services\OsaPdfReportService;
use App\Services\OsaReportService;
use App\Services\ReadmissionExportService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OsaReportController extends Controller
{
    private const PDF_CACHE_TTL_MINUTES = 10;

    private const PDF_CONCURRENCY_SLOTS = 2;

    /**
     * Show OSA reports dashboard with filters, metrics, charts, and data tables.
     */
    public function index(Request $request, OsaReportService $reportService): View
    {
        $validated = $this->validateReportFilters($request);
        $filterOptions = $reportService->getFilterOptions();

        [$startDate, $endDate] = $reportService->resolveDateRange($validated);
        $summary = $reportService->getSummaryStatistics($validated);
        $chartData = $reportService->getChartData($validated);

        $activeTab = $request->query('tab', 'drops');
        if (! in_array($activeTab, ['drops', 'referrals', 'readmissions', 'absences'], true)) {
            $activeTab = 'drops';
        }

        $drops = $reportService->getDroppingRecords($validated, 10);
        $referrals = $reportService->getReferralRecords($validated, 10);
        $readmissions = $reportService->getReadmissionRecords($validated, 10);
        $absences = $reportService->getAbsenceRecords($validated, 10);

        return view('osa-staff.reports', [
            'filters' => $validated,
            'pdfQuery' => $this->normalizeFilterQuery($validated),
            'filterOptions' => $filterOptions,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'summary' => $summary,
            'chartData' => $chartData,
            'activeTab' => $activeTab,
            'drops' => $drops,
            'referrals' => $referrals,
            'readmissions' => $readmissions,
            'absences' => $absences,
        ]);
    }

    /**
     * Stream the institutional PDF report inline for browser viewing, printing, or downloading.
     */
    public function previewPdf(
        Request $request,
        OsaReportService $reportService,
        OsaPdfReportService $pdfService
    ): Response|StreamedResponse {
        $validator = Validator::make($request->query(), $this->reportFilterRules());
        if ($validator->fails()) {
            return $this->pdfErrorResponse('The provided report filters are invalid.', 422);
        }

        $validated = $validator->validated();
        $normalizedFilters = $this->normalizeFilterQuery($validated);

        try {
            [$startDate, $endDate] = $reportService->resolveDateRange($validated);
        } catch (ValidationException) {
            return $this->pdfErrorResponse('The provided report date range is invalid.', 422);
        }

        $schoolYearModelLabel = null;
        $schoolYearLabel = 'All school years';
        if (! empty($validated['school_year_id'])) {
            $sy = SchoolYear::find($validated['school_year_id']);
            if ($sy) {
                $schoolYearModelLabel = "{$sy->year_label} - {$sy->semester}";
                $schoolYearLabel = $schoolYearModelLabel;
            }
        }

        $filename = OsaPdfReportService::buildFilename($normalizedFilters, $schoolYearModelLabel);
        $documentTitle = OsaPdfReportService::buildDocumentTitle($normalizedFilters, $schoolYearModelLabel);
        $contentDisposition = OsaPdfReportService::buildContentDisposition($filename);

        $disk = Storage::disk($this->privateDisk());
        $cacheKey = $this->buildPdfCacheKey($normalizedFilters);
        $cachePath = $this->pdfCachePath($cacheKey);
        $bypassCache = $request->boolean('fresh');

        if (! $bypassCache && $this->isCachedPdfValid($disk, $cachePath)) {
            $size = (int) $disk->size($cachePath);

            return response()->stream(static function () use ($disk, $cachePath): void {
                $stream = $disk->readStream($cachePath);
                if (is_resource($stream)) {
                    fpassthru($stream);
                    fclose($stream);
                }
            }, 200, $this->pdfResponseHeaders($contentDisposition, $size));
        }

        $lock = $this->acquireGenerationLock();
        if ($lock === null) {
            return response('Report generation is currently busy. Please try again in a moment.', 503, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Retry-After' => '5',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        try {
            if (! $bypassCache && $this->isCachedPdfValid($disk, $cachePath)) {
                $size = (int) $disk->size($cachePath);

                return response()->stream(static function () use ($disk, $cachePath): void {
                    $stream = $disk->readStream($cachePath);
                    if (is_resource($stream)) {
                        fpassthru($stream);
                        fclose($stream);
                    }
                }, 200, $this->pdfResponseHeaders($contentDisposition, $size));
            }

            $startedAt = microtime(true);
            $summary = $reportService->getSummaryStatistics($validated);
            $chartData = $reportService->getChartData($validated);
            $tables = $reportService->getAllTabularRecordsForPdf($validated);

            $periodLabel = 'All recorded history';
            if ($startDate && $endDate) {
                $periodLabel = $startDate->format('M j, Y').' to '.$endDate->format('M j, Y');
            } elseif ($startDate) {
                $periodLabel = 'From '.$startDate->format('M j, Y');
            } elseif ($endDate) {
                $periodLabel = 'Through '.$endDate->format('M j, Y');
            }

            $generatedAt = now('Asia/Manila');
            $pdfBinary = $pdfService->generate([
                'filters' => $validated,
                'filterSummary' => $this->buildFilterSummary($validated, $reportService),
                'periodLabel' => $periodLabel,
                'schoolYearLabel' => $schoolYearLabel,
                'generatedAt' => $generatedAt->format('M j, Y, g:i A'),
                'generatedBy' => Auth::user()?->name ?? 'OSA staff',
                'documentTitle' => $documentTitle,
                'summary' => $summary,
                'chartData' => $chartData,
                'drops' => $tables['drops'],
                'referrals' => $tables['referrals'],
                'readmissions' => $tables['readmissions'],
                'absences' => $tables['absences'],
            ]);

            unset($tables, $summary, $chartData);

            // Guard: a response that does not start with %PDF- is invalid/corrupt output.
            if (! str_starts_with($pdfBinary, '%PDF-')) {
                Log::error('OSA report: generator returned invalid PDF output.');

                return $this->pdfErrorResponse('The PDF report could not be generated. Please try again.', 500);
            }

            $this->pruneExpiredCachedPdfs($disk);
            $disk->put($cachePath, $pdfBinary);

            Log::info('OSA report PDF generated.', [
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 1),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'size_bytes' => strlen($pdfBinary),
            ]);

            return response($pdfBinary, 200, $this->pdfResponseHeaders($contentDisposition, strlen($pdfBinary)));
        } catch (\Throwable $exception) {
            Log::error('OSA report PDF generation failed.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return $this->pdfErrorResponse('The PDF report could not be generated. Please try again.', 500);
        } finally {
            $lock->release();
        }
    }

    /**
     * Redirect legacy viewer/download/file bookmarks so old URLs never return 404.
     */
    public function redirectLegacyViewer(Request $request, ?string $token = null): RedirectResponse
    {
        if ($token !== null && Str::isUuid($token)) {
            $meta = Cache::get('osa-report-pdf:'.$token);
            if (is_array($meta) && (int) ($meta['user_id'] ?? 0) === (int) Auth::id() && is_array($meta['filters'] ?? null)) {
                return redirect()->route('osa.reports', $meta['filters']);
            }
        }

        return redirect()->route('osa.reports', $this->normalizeFilterQuery($request->query()));
    }

    /**
     * Download the filter-matched readmission dataset for institutional reporting.
     */
    public function extractReadmissions(
        Request $request,
        OsaReportService $reportService,
        ReadmissionExportService $exportService
    ): BinaryFileResponse {
        $filters = $this->validateReportFilters($request);
        $records = $reportService->getReadmissionExtractionRecords($filters);
        $headers = [
            'Readmission ID', 'Attempt', 'Student ID', 'Student name', 'Program', 'Year level',
            'Class list', 'Course', 'Section', 'Faculty', 'Drop date', 'Drop type', 'Absence hours at drop',
            'Faculty referral note', 'Request status', 'Outcome', 'Reason', 'Request details', 'OSA note',
            'Submitted', 'Processed', 'Processed by', 'Correction requested', 'Excused dates',
            'Excused hours deducted',
        ];
        $rows = $records->map(function (object $record): array {
            $excusedDates = json_decode((string) ($record->excused_dates ?? '[]'), true);

            return [
                (string) $record->readmission_id,
                (string) $record->attempt_number,
                (string) $record->student_number,
                trim($record->first_name.' '.$record->last_name),
                (string) ($record->program ?? ''),
                (string) ($record->year_level ?? ''),
                (string) $record->subject_code,
                (string) $record->course_name,
                (string) ($record->section ?? ''),
                (string) $record->faculty_name,
                (string) ($record->drop_date ?? ''),
                DroppingTransaction::typeLabel($record->drop_type),
                (string) ($record->absence_hours_at_drop ?? ''),
                (string) ($record->instructor_reason ?? ''),
                ReadmissionRequest::statusLabel((string) $record->status),
                ReadmissionRequest::statusLabel($record->outcome),
                ReadmissionRequest::reasonLabel((string) $record->reason_code),
                (string) ($record->reason_details ?? ''),
                (string) ($record->rejection_reason ?? ''),
                (string) $record->submission_date,
                (string) ($record->processed_date ?? ''),
                (string) ($record->processed_by_name ?? ''),
                (string) ($record->correction_requested_at ?? ''),
                implode(', ', is_array($excusedDates) ? $excusedDates : []),
                (string) ($record->excused_hours_deducted ?? ''),
            ];
        })->prepend($headers)->all();
        $path = $exportService->createWorkbook($rows);

        return response()->download(
            $path,
            'readmission-data-extract-'.now('Asia/Manila')->format('Ymd-His').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        )->deleteFileAfterSend(true);
    }

    /**
     * Human-readable list of every active filter, printed in the PDF header.
     *
     * @param  array<string, mixed>  $v
     * @return array<string, string>
     */
    private function buildFilterSummary(array $v, OsaReportService $reportService): array
    {
        $options = $reportService->getFilterOptions();
        $summary = [];

        if (! empty($v['program'])) {
            $summary['Program'] = $v['program'];
        }
        if (! empty($v['year_level'])) {
            $summary['Year level'] = 'Year '.$v['year_level'];
        }
        if (! empty($v['section'])) {
            $summary['Section'] = $v['section'];
        }
        if (! empty($v['faculty_id'])) {
            $faculty = collect($options['faculty'] ?? [])->firstWhere('faculty_id', (int) $v['faculty_id']);
            $summary['Faculty'] = $faculty->full_name ?? ('#'.$v['faculty_id']);
        }
        if (! empty($v['status'])) {
            $labels = $options['statuses'] ?? [];
            $summary['Statuses'] = collect($v['status'])->map(fn ($s) => $labels[$s] ?? $s)->implode(', ');
        }

        return $summary;
    }

    /**
     * Normalize filter values for deterministic URLs and cache keys.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function normalizeFilterQuery(array $filters): array
    {
        $allowed = [
            'school_year_id',
            'program',
            'date_from',
            'date_to',
            'month',
            'quarter',
            'year',
            'year_level',
            'section',
            'faculty_id',
            'status',
        ];

        $normalized = [];
        foreach ($allowed as $key) {
            if (! array_key_exists($key, $filters)) {
                continue;
            }
            $value = $filters[$key];
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            if (is_array($value)) {
                $items = array_values(array_unique(array_filter(array_map('strval', $value))));
                sort($items);
                if ($items !== []) {
                    $normalized[$key] = $items;
                }
            } else {
                $normalized[$key] = $value;
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $normalizedFilters
     */
    private function buildPdfCacheKey(array $normalizedFilters): string
    {
        $payload = [
            'user_id' => (int) Auth::id(),
            'role' => (string) (Auth::user()?->role ?? ''),
            'filters' => $normalizedFilters,
            'version' => $this->dataVersionMarker(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function dataVersionMarker(): string
    {
        $tables = [
            'dropping_transactions',
            'readmission_requests',
            'attendance_records',
            'students',
            'courses',
            'enrollments',
            'school_years',
            'faculty_members',
        ];

        $parts = [];
        foreach ($tables as $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) as cnt, MAX(updated_at) as max_updated')->first();
            $parts[] = $table.':'.($row->cnt ?? 0).':'.($row->max_updated ?? '');
        }

        return sha1(implode('|', $parts));
    }

    private function pdfCachePath(string $cacheKey): string
    {
        return 'osa-report-cache/'.Auth::id().'/'.$cacheKey.'.pdf';
    }

    private function isCachedPdfValid(Filesystem $disk, string $path): bool
    {
        if (! $disk->exists($path)) {
            return false;
        }

        $cutoff = now()->subMinutes(self::PDF_CACHE_TTL_MINUTES)->getTimestamp();

        return $disk->lastModified($path) >= $cutoff;
    }

    private function pruneExpiredCachedPdfs(Filesystem $disk): void
    {
        $dir = 'osa-report-cache/'.Auth::id();
        $cutoff = now()->subMinutes(self::PDF_CACHE_TTL_MINUTES)->getTimestamp();

        foreach ($disk->files($dir) as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
            }
        }
    }

    private function acquireGenerationLock(): ?Lock
    {
        for ($slot = 1; $slot <= self::PDF_CONCURRENCY_SLOTS; $slot++) {
            $lock = Cache::lock('osa-report-pdf-slot-'.$slot, 60);
            if ($lock->get()) {
                return $lock;
            }
        }

        // Briefly wait on slot 1 before returning HTTP 503.
        $fallback = Cache::lock('osa-report-pdf-slot-1', 60);

        try {
            if ($fallback->block(2)) {
                return $fallback;
            }
        } catch (LockTimeoutException) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function pdfResponseHeaders(string $contentDisposition, int $contentLength): array
    {
        return [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $contentDisposition,
            'Content-Length' => (string) $contentLength,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ];
    }

    private function pdfErrorResponse(string $message, int $status): Response
    {
        return response($message, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function privateDisk(): string
    {
        return (string) config('filesystems.private_disk', 'local');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateReportFilters(Request $request): array
    {
        return $request->validate($this->reportFilterRules());
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function reportFilterRules(): array
    {
        return [
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'quarter' => ['nullable', 'integer', 'between:1,4'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'school_year_id' => ['nullable', 'integer', 'exists:school_years,school_year_id'],
            'program' => ['nullable', 'string', 'max:50', 'regex:/^[\pL\pN\s\-_.()\/]+$/u'],
            'year_level' => ['nullable', 'integer', 'between:1,5'],
            'section' => ['nullable', 'string', 'max:50', 'regex:/^[\pL\pN\s\-_.()\/]+$/u'],
            'faculty_id' => ['nullable', 'integer', 'exists:faculty_members,faculty_id'],
            'status' => ['nullable', 'array'],
            'status.*' => ['string', 'in:pending,approved,excused,not_excused,rejected'],
        ];
    }
}
