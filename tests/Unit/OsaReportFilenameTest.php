<?php

namespace Tests\Unit;

use App\Services\OsaPdfReportService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class OsaReportFilenameTest extends TestCase
{
    public function test_builds_all_recorded_history_filename_when_no_filters_given(): void
    {
        $date = CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Manila');

        $filename = OsaPdfReportService::buildFilename([], null, $date);

        $this->assertSame('UB-OSA-Report_All-Recorded-History_2026-12-16.pdf', $filename);
    }

    public function test_builds_school_year_filename_and_replaces_spaces_and_slashes(): void
    {
        $date = CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Manila');

        $filename = OsaPdfReportService::buildFilename(
            ['school_year_id' => 1],
            '2026-2027 - 1st Semester',
            $date
        );

        $this->assertSame('UB-OSA-Report_SY-2026-2027-1st-Semester_2026-12-16.pdf', $filename);
    }

    public function test_builds_date_range_filename(): void
    {
        $date = CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Manila');

        $filename = OsaPdfReportService::buildFilename([
            'date_from' => '2026-09-01',
            'date_to' => '2026-12-16',
        ], null, $date);

        $this->assertSame('UB-OSA-Report_2026-09-01_to_2026-12-16_2026-12-16.pdf', $filename);
    }

    public function test_converts_utc_timestamp_to_asia_manila_date(): void
    {
        // 2026-11-06 19:18:50 UTC is 2026-11-07 03:18:50 Asia/Manila
        $utcDate = CarbonImmutable::parse('2026-11-06 19:18:50', 'UTC');

        $filename = OsaPdfReportService::buildFilename(['program' => 'BSIT'], null, $utcDate);

        $this->assertSame('UB-OSA-Report_BSIT_2026-11-07.pdf', $filename);
    }

    public function test_sanitizes_special_characters_and_header_injection_sequences(): void
    {
        $date = CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Manila');

        $filename = OsaPdfReportService::buildFilename([
            'program' => "BSIT / CS;\r\n<script>\"evil\"",
        ], null, $date);

        $this->assertMatchesRegularExpression('/^UB-OSA-Report_[A-Za-z0-9_-]+_\d{4}-\d{2}-\d{2}\.pdf$/', $filename);
        $this->assertStringNotContainsString("\r", $filename);
        $this->assertStringNotContainsString("\n", $filename);
        $this->assertStringNotContainsString('"', $filename);
        $this->assertStringNotContainsString('/', $filename);
    }

    public function test_caps_filename_length_under_100_characters_for_very_long_values(): void
    {
        $date = CarbonImmutable::parse('2026-12-16 10:00:00', 'Asia/Manila');

        $filename = OsaPdfReportService::buildFilename([
            'program' => str_repeat('VeryLongProgramName', 8),
            'date_from' => '2026-01-01',
            'date_to' => '2026-12-31',
        ], '2026-2027 - 1st Semester Extended Label', $date);

        $this->assertLessThanOrEqual(100, strlen($filename));
        $this->assertStringEndsWith('_2026-12-16.pdf', $filename);
    }

    public function test_builds_inline_content_disposition_header(): void
    {
        $header = OsaPdfReportService::buildContentDisposition('UB-OSA-Report_BSIT_2026-12-16.pdf');

        $this->assertSame(
            'inline; filename="UB-OSA-Report_BSIT_2026-12-16.pdf"; filename*=UTF-8\'\'UB-OSA-Report_BSIT_2026-12-16.pdf',
            $header
        );
    }
}
