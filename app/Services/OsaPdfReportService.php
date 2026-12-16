<?php

namespace Mpdf {
    if (! \function_exists('Mpdf\is_writable')) {
        /**
         * Compatibility polyfill for PHP's is_writable() on Windows environments
         * where directory token inspection fails despite actual write permissions.
         */
        function is_writable(string $path): bool
        {
            if (\is_writable($path)) {
                return true;
            }

            if (is_dir($path)) {
                $test = rtrim($path, '/\\').DIRECTORY_SEPARATOR.'.is_writable_test_'.uniqid('', true);
                $fp = @fopen($test, 'w');
                if ($fp !== false) {
                    fclose($fp);
                    @unlink($test);

                    return true;
                }

                return false;
            }

            $fp = @fopen($path, 'a');
            if ($fp !== false) {
                fclose($fp);

                return true;
            }

            return false;
        }
    }
}

namespace App\Services {

    use Carbon\CarbonInterface;
    use Mpdf\HTMLParserMode;
    use Mpdf\Mpdf;
    use Mpdf\Output\Destination;
    use RuntimeException;

    class OsaPdfReportService
    {
        private const MAX_FILENAME_LENGTH = 100;

        private const TABLE_CHUNK_SIZE = 150;

        /**
         * Build a clean, ASCII-safe PDF filename reflecting applied report filters.
         *
         * Format: UB-OSA-Report_<Scope>_<YYYY-MM-DD>.pdf
         *
         * @param  array<string, mixed>  $filters
         */
        public static function buildFilename(
            array $filters = [],
            ?string $schoolYearLabel = null,
            ?CarbonInterface $date = null
        ): string {
            $manilaDate = ($date ?? now('Asia/Manila'))->copy()->setTimezone('Asia/Manila')->format('Y-m-d');
            $scope = self::buildScopeSlug($filters, $schoolYearLabel);

            $prefix = 'UB-OSA-Report_';
            $suffix = '_'.$manilaDate.'.pdf';
            $maxScopeLen = self::MAX_FILENAME_LENGTH - strlen($prefix) - strlen($suffix);

            if (strlen($scope) > $maxScopeLen) {
                $scope = rtrim(substr($scope, 0, $maxScopeLen), '-_');
            }

            if ($scope === '') {
                $scope = 'Filtered';
            }

            return $prefix.$scope.$suffix;
        }

        /**
         * Build a human-readable internal PDF document title from applied filters.
         *
         * @param  array<string, mixed>  $filters
         */
        public static function buildDocumentTitle(array $filters = [], ?string $schoolYearLabel = null): string
        {
            $parts = [];

            if ($schoolYearLabel !== null && trim($schoolYearLabel) !== '') {
                $parts[] = trim($schoolYearLabel);
            }

            if (! empty($filters['program']) && is_string($filters['program'])) {
                $parts[] = trim($filters['program']);
            }

            if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
                $parts[] = $filters['date_from'].' to '.$filters['date_to'];
            } elseif (! empty($filters['date_from'])) {
                $parts[] = 'From '.$filters['date_from'];
            } elseif (! empty($filters['date_to'])) {
                $parts[] = 'Through '.$filters['date_to'];
            }

            if ($parts === []) {
                $scope = self::hasAdditionalFilters($filters) ? 'Filtered Scope' : 'All Recorded History';
            } else {
                $scope = implode(', ', $parts);
            }

            return 'OSA Institutional Report - '.$scope;
        }

        /**
         * Build a safe Content-Disposition header value for inline PDF display.
         */
        public static function buildContentDisposition(string $filename): string
        {
            $safeName = self::sanitizeToken(pathinfo($filename, PATHINFO_FILENAME));
            if ($safeName === '') {
                $safeName = 'UB-OSA-Report';
            }
            $finalName = $safeName.'.pdf';

            return 'inline; filename="'.$finalName.'"; filename*=UTF-8\'\''.rawurlencode($finalName);
        }

        /**
         * Build a compact, sanitized scope slug for the filename.
         *
         * @param  array<string, mixed>  $filters
         */
        private static function buildScopeSlug(array $filters, ?string $schoolYearLabel = null): string
        {
            $parts = [];

            if ($schoolYearLabel !== null && trim($schoolYearLabel) !== '') {
                $syToken = self::sanitizeToken('SY-'.$schoolYearLabel);
                if ($syToken !== '') {
                    $parts[] = $syToken;
                }
            } elseif (! empty($filters['school_year_id'])) {
                $parts[] = 'SY-'.self::sanitizeToken((string) $filters['school_year_id']);
            }

            if (! empty($filters['program']) && is_string($filters['program'])) {
                $programToken = self::sanitizeToken($filters['program']);
                if ($programToken !== '') {
                    $parts[] = $programToken;
                }
            }

            if (! empty($filters['date_from']) && ! empty($filters['date_to'])) {
                $from = self::sanitizeToken((string) $filters['date_from']);
                $to = self::sanitizeToken((string) $filters['date_to']);
                if ($from !== '' && $to !== '') {
                    $parts[] = $from.'_to_'.$to;
                }
            } elseif (! empty($filters['date_from'])) {
                $from = self::sanitizeToken((string) $filters['date_from']);
                if ($from !== '') {
                    $parts[] = 'From-'.$from;
                }
            } elseif (! empty($filters['date_to'])) {
                $to = self::sanitizeToken((string) $filters['date_to']);
                if ($to !== '') {
                    $parts[] = 'Through-'.$to;
                }
            } elseif (! empty($filters['year'])) {
                $year = self::sanitizeToken((string) $filters['year']);
                if (! empty($filters['quarter'])) {
                    $parts[] = 'Q'.self::sanitizeToken((string) $filters['quarter']).'-'.$year;
                } elseif (! empty($filters['month'])) {
                    $parts[] = $year.'-'.str_pad(self::sanitizeToken((string) $filters['month']), 2, '0', STR_PAD_LEFT);
                } elseif ($year !== '') {
                    $parts[] = $year;
                }
            }

            if ($parts === []) {
                if (! empty($filters['year_level'])) {
                    $parts[] = 'Yr-'.self::sanitizeToken((string) $filters['year_level']);
                }
                if (! empty($filters['section']) && is_string($filters['section'])) {
                    $sectionToken = self::sanitizeToken($filters['section']);
                    if ($sectionToken !== '') {
                        $parts[] = $sectionToken;
                    }
                }
                if (! empty($filters['status']) && is_array($filters['status'])) {
                    $statusToken = self::sanitizeToken(implode('-', array_map('strval', $filters['status'])));
                    if ($statusToken !== '') {
                        $parts[] = $statusToken;
                    }
                }
                if (! empty($filters['faculty_id'])) {
                    $parts[] = 'Faculty-'.self::sanitizeToken((string) $filters['faculty_id']);
                }
            }

            if ($parts === []) {
                return 'All-Recorded-History';
            }

            return implode('_', $parts);
        }

        /**
         * @param  array<string, mixed>  $filters
         */
        private static function hasAdditionalFilters(array $filters): bool
        {
            foreach (['year_level', 'section', 'faculty_id', 'status', 'year', 'month', 'quarter'] as $key) {
                if (! empty($filters[$key])) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Sanitize an arbitrary string to ASCII letters, numbers, hyphens, and underscores.
         */
        private static function sanitizeToken(string $value): string
        {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            $normalized = $ascii !== false ? $ascii : $value;
            $normalized = preg_replace('/[\s\/\\\\]+/', '-', trim($normalized)) ?? '';
            $normalized = preg_replace('/[^A-Za-z0-9_-]+/', '', $normalized) ?? '';
            $normalized = preg_replace('/-{2,}/', '-', $normalized) ?? '';

            return trim($normalized, '-_');
        }

        /**
         * Generate institutional PDF report.
         *
         * @param  array<string, mixed>  $data
         */
        public function generate(array $data): string
        {
            $tempDir = storage_path('app/mpdf-temp');

            if (! is_dir($tempDir)) {
                if (! @mkdir($tempDir, 0755, true) && ! is_dir($tempDir)) {
                    throw new RuntimeException(
                        'Unable to create mPDF temporary directory: '.$tempDir
                    );
                }
            }

            // Verify that PHP can write to the directory.
            if (! is_writable($tempDir)) {
                throw new RuntimeException(
                    'mPDF temporary directory is not writable: '.$tempDir
                );
            }

            $this->pruneStaleTempFiles($tempDir);

            $tempChartFiles = [];
            $chartPaths = [];

            if (! empty($data['chartData']) && is_array($data['chartData'])) {
                $chartPaths = $this->createChartSvgs($data['chartData'], $tempDir, $tempChartFiles);
            } else {
                // Backward-compatible fallback if base64 PNGs were explicitly passed.
                $chartKeys = ['chart_drops', 'chart_excused', 'chart_timeline', 'chart_status', 'chart_absence'];
                foreach ($chartKeys as $key) {
                    $base64 = $data['charts'][$key] ?? null;
                    if ($base64 && is_string($base64) && str_starts_with($base64, 'data:image')) {
                        $parts = explode(',', $base64, 2);
                        if (isset($parts[1])) {
                            $decoded = base64_decode($parts[1]);
                            if ($decoded !== false) {
                                $tempFile = $tempDir.DIRECTORY_SEPARATOR.uniqid('chart_', true).'.png';
                                file_put_contents($tempFile, $decoded);
                                $tempChartFiles[] = $tempFile;
                                $chartPaths[$key] = $tempFile;
                            }
                        }
                    }
                }
            }

            $data['chart_paths'] = $chartPaths;
            $data['logo_path'] = $this->resolveFlatLogoPath($tempDir);

            $mpdf = null;

            try {
                $mpdf = new Mpdf([
                    'tempDir' => $tempDir,
                    'mode' => 'utf-8',
                    'format' => 'A4',
                    'margin_left' => 12,
                    'margin_right' => 12,
                    'margin_top' => 14,
                    'margin_bottom' => 18,
                    'margin_header' => 6,
                    'margin_footer' => 8,
                    'default_font' => 'sans-serif',
                    'useSubstitutions' => false,
                    'simpleTables' => true,
                ]);

                $title = $data['documentTitle'] ?? 'OSA Institutional Report';
                $mpdf->SetTitle((string) $title);
                $mpdf->SetAuthor('University of Baguio - Office of Student Affairs');
                $mpdf->SetCreator('ADRS System');

                // Footer with page numbering
                $mpdf->SetHTMLFooter('
                    <table width="100%" style="border-top: 1px solid #d1d5db; font-size: 8pt; color: #6b7280; font-family: sans-serif; padding-top: 4px;">
                        <tr>
                            <td width="50%" align="left">University of Baguio &bull; Office of Student Affairs</td>
                            <td width="50%" align="right">Page {PAGENO} of {nbpg} &bull; Confidential</td>
                        </tr>
                    </table>
                ');

                $this->writeReportHtmlInChunks($mpdf, $data);

                $output = $mpdf->Output('', Destination::STRING_RETURN);

                return $output;
            } catch (\Throwable $exception) {
                throw new RuntimeException('Failed to generate PDF report: '.$exception->getMessage(), 0, $exception);
            } finally {
                unset($mpdf, $data);
                foreach ($tempChartFiles as $file) {
                    if (file_exists($file)) {
                        @unlink($file);
                    }
                }
            }
        }

        /**
         * Render and feed the PDF template to mPDF in smaller HTML chunks to reduce peak parser memory.
         *
         * @param  array<string, mixed>  $data
         */
        private function writeReportHtmlInChunks(Mpdf $mpdf, array $data): void
        {
            // For large datasets, split oversized table collections into bounded sub-batches of rows.
            $drops = collect($data['drops'] ?? []);
            $referrals = collect($data['referrals'] ?? []);
            $readmissions = collect($data['readmissions'] ?? []);
            $absences = collect($data['absences'] ?? []);

            $html = view('osa-staff.reports-pdf', [
                ...$data,
                'drops' => $drops,
                'referrals' => $referrals,
                'readmissions' => $readmissions,
                'absences' => $absences,
            ])->render();

            if (preg_match('/<style>(.*?)<\/style>/s', $html, $cssMatch)) {
                $mpdf->WriteHTML($cssMatch[1], HTMLParserMode::HEADER_CSS);
            }

            $body = preg_match('/<body>(.*)<\/body>/s', $html, $bodyMatch) ? $bodyMatch[1] : $html;
            unset($html, $cssMatch, $bodyMatch, $drops, $referrals, $readmissions, $absences);

            $sections = preg_split('/(?=<div class="section-heading">)/', $body) ?: [$body];
            unset($body);

            foreach ($sections as $section) {
                if (trim($section) === '') {
                    continue;
                }

                // If a single table section is very large, split its <tbody> rows into chunks
                // while repeating the table header so mPDF never parses an enormous table string at once.
                if (
                    strlen($section) > 120000
                    && preg_match('/^(.*?<table class="data-table">\s*<thead>.*?<\/thead>\s*<tbody>)(.*?)(<\/tbody>\s*<\/table>.*)$/s', $section, $m)
                ) {
                    $prefix = $m[1];
                    $rowsHtml = $m[2];
                    $suffix = $m[3];
                    $rowBlocks = preg_split('/(?<=<\/tr>)/', $rowsHtml) ?: [$rowsHtml];
                    unset($rowsHtml, $m);

                    foreach (array_chunk($rowBlocks, self::TABLE_CHUNK_SIZE) as $index => $chunk) {
                        $tableOpen = $index === 0
                            ? $prefix
                            : preg_replace('/^.*?(<table class="data-table">)/s', '$1', $prefix);
                        $mpdf->WriteHTML($tableOpen.implode('', $chunk).$suffix, HTMLParserMode::HTML_BODY);
                    }
                    unset($rowBlocks);

                    continue;
                }

                $mpdf->WriteHTML($section, HTMLParserMode::HTML_BODY);
            }
        }

        /**
         * Create a small, flat (non-alpha, non-interlaced) logo PNG for mPDF so it never decodes
         * the full 2048px transparent asset on every request.
         */
        private function resolveFlatLogoPath(string $tempDir): string
        {
            $source = public_path('ub-logo-light.png');
            if (! file_exists($source) || ! function_exists('imagecreatefrompng')) {
                return $source;
            }

            $cached = $tempDir.DIRECTORY_SEPARATOR.'ub-logo-flat.png';
            if (file_exists($cached) && filemtime($cached) >= filemtime($source)) {
                return $cached;
            }

            $srcImg = @imagecreatefrompng($source);
            if ($srcImg === false) {
                return $source;
            }

            $srcW = imagesx($srcImg);
            $srcH = imagesy($srcImg);
            $dstW = 240;
            $dstH = max(1, (int) round($srcH * ($dstW / max(1, $srcW))));

            $dstImg = imagecreatetruecolor($dstW, $dstH);
            if ($dstImg === false) {
                imagedestroy($srcImg);

                return $source;
            }

            $white = imagecolorallocate($dstImg, 255, 255, 255);
            imagefill($dstImg, 0, 0, $white);
            imagealphablending($dstImg, true);
            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
            imagealphablending($dstImg, false);
            imagesavealpha($dstImg, false);
            imageinterlace($dstImg, false);
            imagepng($dstImg, $cached, 6);

            imagedestroy($srcImg);
            imagedestroy($dstImg);

            return file_exists($cached) ? $cached : $source;
        }

        /**
         * Remove stale temporary chart/mPDF files older than 1 hour.
         */
        private function pruneStaleTempFiles(string $tempDir): void
        {
            $cutoff = time() - 3600;
            foreach (glob($tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (! is_file($file) || basename($file) === 'ub-logo-flat.png') {
                    continue;
                }
                if ((int) @filemtime($file) < $cutoff) {
                    @unlink($file);
                }
            }
        }

        /**
         * Generate lightweight vector SVG files matching the 5 report charts.
         *
         * @param  array<string, mixed>  $chartData
         * @param  array<int, string>  $tempFiles
         * @return array<string, string>
         */
        private function createChartSvgs(array $chartData, string $tempDir, array &$tempFiles): array
        {
            $paths = [];

            $specs = [
                'chart_drops' => $this->renderVerticalBarSvg(
                    $chartData['drops']['labels'] ?? [],
                    $chartData['drops']['data'] ?? [],
                    ['#3b82f6', '#f59e0b', '#ef4444', '#dc2626', '#991b1b']
                ),
                'chart_excused' => $this->renderDoughnutSvg(
                    $chartData['excused']['labels'] ?? ['Excused', 'Not excused', 'Pending'],
                    $chartData['excused']['data'] ?? [0, 0, 0],
                    ['#10b981', '#ef4444', '#f59e0b']
                ),
                'chart_timeline' => $this->renderGroupedBarSvg(
                    $chartData['timeline']['labels'] ?? [],
                    [
                        ['label' => 'Faculty referrals', 'color' => '#6366f1', 'data' => $chartData['timeline']['referrals'] ?? []],
                        ['label' => 'Readmission requests', 'color' => '#ec4899', 'data' => $chartData['timeline']['readmissions'] ?? []],
                    ]
                ),
                'chart_status' => $this->renderVerticalBarSvg(
                    $chartData['status']['labels'] ?? [],
                    $chartData['status']['data'] ?? [],
                    ['#f59e0b', '#3b82f6', '#10b981', '#ef4444', '#6b7280']
                ),
                'chart_absence' => $this->renderHorizontalBarSvg(
                    ! empty($chartData['absence']['labels']) ? $chartData['absence']['labels'] : ['No absence records'],
                    ! empty($chartData['absence']['data']) ? $chartData['absence']['data'] : [0],
                    '#b91c1c'
                ),
            ];

            foreach ($specs as $key => $svg) {
                $file = $tempDir.DIRECTORY_SEPARATOR.uniqid($key.'_', true).'.svg';
                file_put_contents($file, $svg);
                $tempFiles[] = $file;
                $paths[$key] = $file;
            }

            return $paths;
        }

        /**
         * @param  array<int, string>  $labels
         * @param  array<int, int|float>  $values
         * @param  array<int, string>  $colors
         */
        private function renderVerticalBarSvg(array $labels, array $values, array $colors, int $w = 420, int $h = 220): string
        {
            $padL = 36;
            $padR = 12;
            $padT = 14;
            $padB = 38;
            $plotW = $w - $padL - $padR;
            $plotH = $h - $padT - $padB;
            $numeric = array_map(static fn ($v): float => max(0.0, (float) $v), $values);
            $max = max(1, (int) ceil(max($numeric ?: [0])));
            $count = max(1, count($labels));
            $slotW = $plotW / $count;
            $barW = min(38.0, $slotW * 0.56);

            $out = ['<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">'];
            $out[] = '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';

            for ($step = 0; $step <= 4; $step++) {
                $y = round($padT + $plotH - ($plotH * ($step / 4)), 1);
                $tick = (int) round($max * ($step / 4));
                $out[] = '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($w - $padR).'" y2="'.$y.'" stroke="#e5e7eb" stroke-width="1"/>';
                $out[] = '<text x="'.($padL - 5).'" y="'.($y + 3).'" text-anchor="end" font-family="sans-serif" font-size="9" fill="#4b5563">'.$tick.'</text>';
            }

            foreach ($labels as $i => $label) {
                $val = $numeric[$i] ?? 0.0;
                $x = round($padL + ($i * $slotW) + (($slotW - $barW) / 2), 1);
                $barH = $val > 0 ? max(2.0, round(($val / $max) * $plotH, 1)) : 0.0;
                $y = round($padT + $plotH - $barH, 1);
                $color = $colors[$i % max(1, count($colors))];

                if ($barH > 0) {
                    $out[] = '<rect x="'.$x.'" y="'.$y.'" width="'.$barW.'" height="'.$barH.'" rx="2" fill="'.$color.'"/>';
                }

                $lx = round($padL + ($i * $slotW) + ($slotW / 2), 1);
                $short = mb_strimwidth((string) $label, 0, 14, '...');
                $out[] = '<text x="'.$lx.'" y="'.($padT + $plotH + 14).'" text-anchor="middle" font-family="sans-serif" font-size="9" fill="#374151">'.htmlspecialchars($short, ENT_XML1).'</text>';
            }

            $out[] = '</svg>';

            return implode('', $out);
        }

        /**
         * @param  array<int, string>  $labels
         * @param  array<int, array{label: string, color: string, data: array<int, int|float>}>  $series
         */
        private function renderGroupedBarSvg(array $labels, array $series, int $w = 420, int $h = 220): string
        {
            $padL = 36;
            $padR = 12;
            $padT = 14;
            $padB = 54;
            $plotW = $w - $padL - $padR;
            $plotH = $h - $padT - $padB;

            $allVals = [0.0];
            foreach ($series as $s) {
                foreach ($s['data'] as $v) {
                    $allVals[] = max(0.0, (float) $v);
                }
            }
            $max = max(1, (int) ceil(max($allVals)));
            $count = max(1, count($labels));
            $slotW = $plotW / $count;
            $sCount = max(1, count($series));
            $barW = min(18.0, ($slotW * 0.72) / $sCount);
            $groupW = $barW * $sCount + 2 * ($sCount - 1);

            $out = ['<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">'];
            $out[] = '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';

            for ($step = 0; $step <= 4; $step++) {
                $y = round($padT + $plotH - ($plotH * ($step / 4)), 1);
                $tick = (int) round($max * ($step / 4));
                $out[] = '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($w - $padR).'" y2="'.$y.'" stroke="#e5e7eb" stroke-width="1"/>';
                $out[] = '<text x="'.($padL - 5).'" y="'.($y + 3).'" text-anchor="end" font-family="sans-serif" font-size="9" fill="#4b5563">'.$tick.'</text>';
            }

            $labelStride = $count > 8 ? (int) ceil($count / 6) : 1;
            foreach ($labels as $i => $label) {
                $groupX = $padL + ($i * $slotW) + (($slotW - $groupW) / 2);
                foreach ($series as $si => $s) {
                    $val = max(0.0, (float) ($s['data'][$i] ?? 0));
                    $barH = $val > 0 ? max(2.0, round(($val / $max) * $plotH, 1)) : 0.0;
                    $bx = round($groupX + $si * ($barW + 2), 1);
                    $by = round($padT + $plotH - $barH, 1);
                    if ($barH > 0) {
                        $out[] = '<rect x="'.$bx.'" y="'.$by.'" width="'.$barW.'" height="'.$barH.'" rx="1.5" fill="'.$s['color'].'"/>';
                    }
                }
                if ($i % $labelStride === 0) {
                    $lx = round($padL + ($i * $slotW) + ($slotW / 2), 1);
                    $short = mb_strimwidth((string) $label, 0, 10, '');
                    $out[] = '<text x="'.$lx.'" y="'.($padT + $plotH + 13).'" text-anchor="middle" font-family="sans-serif" font-size="8.5" fill="#374151">'.htmlspecialchars($short, ENT_XML1).'</text>';
                }
            }

            // Legend centered at bottom
            $legendY = $h - 14;
            $lx = 90;
            foreach ($series as $s) {
                $out[] = '<rect x="'.$lx.'" y="'.($legendY - 8).'" width="9" height="9" rx="1.5" fill="'.$s['color'].'"/>';
                $out[] = '<text x="'.($lx + 13).'" y="'.$legendY.'" font-family="sans-serif" font-size="9" fill="#374151">'.htmlspecialchars($s['label'], ENT_XML1).'</text>';
                $lx += 135;
            }

            $out[] = '</svg>';

            return implode('', $out);
        }

        /**
         * @param  array<int, string>  $labels
         * @param  array<int, int|float>  $values
         * @param  array<int, string>  $colors
         */
        private function renderDoughnutSvg(array $labels, array $values, array $colors, int $w = 420, int $h = 220): string
        {
            $numeric = array_map(static fn ($v): float => max(0.0, (float) $v), $values);
            $total = array_sum($numeric);
            $cx = 130.0;
            $cy = 105.0;
            $rOut = 74.0;
            $rIn = 42.0;

            $out = ['<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">'];
            $out[] = '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';

            if ($total <= 0) {
                $out[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$rOut.'" fill="#d1d5db"/>';
                $out[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$rIn.'" fill="#ffffff"/>';
                $out[] = '<rect x="235" y="96" width="10" height="10" rx="2" fill="#d1d5db"/>';
                $out[] = '<text x="251" y="105" font-family="sans-serif" font-size="10" fill="#4b5563">No data</text>';
            } else {
                $startDeg = -90.0;
                $nonZeroSlices = array_filter($numeric, static fn ($v): bool => $v > 0);
                if (count($nonZeroSlices) === 1) {
                    $onlyIdx = (int) array_key_first($nonZeroSlices);
                    $color = $colors[$onlyIdx % count($colors)];
                    $out[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$rOut.'" fill="'.$color.'"/>';
                    $out[] = '<circle cx="'.$cx.'" cy="'.$cy.'" r="'.$rIn.'" fill="#ffffff"/>';
                } else {
                    foreach ($numeric as $i => $val) {
                        if ($val <= 0) {
                            continue;
                        }
                        $sweepDeg = ($val / $total) * 360.0;
                        $endDeg = $startDeg + $sweepDeg;
                        $largeArc = $sweepDeg > 180.0 ? 1 : 0;

                        $a1 = deg2rad($startDeg);
                        $a2 = deg2rad($endDeg);
                        $x1 = round($cx + $rOut * cos($a1), 2);
                        $y1 = round($cy + $rOut * sin($a1), 2);
                        $x2 = round($cx + $rOut * cos($a2), 2);
                        $y2 = round($cy + $rOut * sin($a2), 2);
                        $ix2 = round($cx + $rIn * cos($a2), 2);
                        $iy2 = round($cy + $rIn * sin($a2), 2);
                        $ix1 = round($cx + $rIn * cos($a1), 2);
                        $iy1 = round($cy + $rIn * sin($a1), 2);

                        $d = "M {$x1} {$y1} A {$rOut} {$rOut} 0 {$largeArc} 1 {$x2} {$y2} L {$ix2} {$iy2} A {$rIn} {$rIn} 0 {$largeArc} 0 {$ix1} {$iy1} Z";
                        $color = $colors[$i % count($colors)];
                        $out[] = '<path d="'.$d.'" fill="'.$color.'" stroke="#ffffff" stroke-width="1.5"/>';
                        $startDeg = $endDeg;
                    }
                }

                // Right-side legend with counts
                $ly = 68;
                foreach ($labels as $i => $label) {
                    $color = $colors[$i % count($colors)];
                    $val = (int) round($numeric[$i] ?? 0);
                    $out[] = '<rect x="235" y="'.($ly - 9).'" width="10" height="10" rx="2" fill="'.$color.'"/>';
                    $out[] = '<text x="251" y="'.$ly.'" font-family="sans-serif" font-size="10" fill="#374151">'.htmlspecialchars((string) $label, ENT_XML1).' ('.$val.')</text>';
                    $ly += 24;
                }
            }

            $out[] = '</svg>';

            return implode('', $out);
        }

        /**
         * @param  array<int, string>  $labels
         * @param  array<int, int|float>  $values
         */
        private function renderHorizontalBarSvg(array $labels, array $values, string $color, int $w = 760, int $h = 210): string
        {
            $padL = 110;
            $padR = 24;
            $padT = 12;
            $padB = 26;
            $plotW = $w - $padL - $padR;
            $plotH = $h - $padT - $padB;
            $numeric = array_map(static fn ($v): float => max(0.0, (float) $v), $values);
            $max = max(1.0, (float) ceil(max($numeric ?: [0])));
            $count = max(1, count($labels));
            $slotH = $plotH / $count;
            $barH = min(18.0, $slotH * 0.62);

            $out = ['<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.$h.'" viewBox="0 0 '.$w.' '.$h.'">'];
            $out[] = '<rect width="'.$w.'" height="'.$h.'" fill="#ffffff"/>';

            for ($step = 0; $step <= 4; $step++) {
                $x = round($padL + ($plotW * ($step / 4)), 1);
                $tick = (int) round($max * ($step / 4));
                $out[] = '<line x1="'.$x.'" y1="'.$padT.'" x2="'.$x.'" y2="'.($padT + $plotH).'" stroke="#e5e7eb" stroke-width="1"/>';
                $out[] = '<text x="'.$x.'" y="'.($padT + $plotH + 14).'" text-anchor="middle" font-family="sans-serif" font-size="9" fill="#4b5563">'.$tick.'</text>';
            }

            foreach ($labels as $i => $label) {
                $val = $numeric[$i] ?? 0.0;
                $y = round($padT + ($i * $slotH) + (($slotH - $barH) / 2), 1);
                $bw = $val > 0 ? max(2.0, round(($val / $max) * $plotW, 1)) : 0.0;
                $short = mb_strimwidth((string) $label, 0, 18, '...');
                $out[] = '<text x="'.($padL - 8).'" y="'.round($y + ($barH / 2) + 3, 1).'" text-anchor="end" font-family="sans-serif" font-size="9" fill="#374151">'.htmlspecialchars($short, ENT_XML1).'</text>';
                if ($bw > 0) {
                    $out[] = '<rect x="'.$padL.'" y="'.$y.'" width="'.$bw.'" height="'.$barH.'" rx="2" fill="'.$color.'"/>';
                }
            }

            $out[] = '</svg>';

            return implode('', $out);
        }
    }
}
