<?php
namespace App\Services;

use App\Models\AssessmentReviewModel;

/**
 * Report PDF file names and file lookup.
 *
 * Name format: {assessment_id}-{Pattern-Title}-{First}-{Last}-{m-d-Y}[-Manager-Report][-v{n}].pdf
 * e.g. 1-Executive-Amit-Kumar-11-17-2026.pdf
 *
 * The name is stored when the PDF is written: assessments.pdf_filename / manager_pdf_filename for the
 * original report, assessment_reviews.pdf_filename / manager_pdf_filename for a validated version.
 * Lookups read the stored name first and fall back to the old name format (and then a disk search),
 * so reports made before the rename keep working. The WordPress copy of this lookup is
 * mytemp_get_assessment_pdf_path() (Plugin 1) and affcp_get_manager_report_pdf_path() (Plugin 2).
 */
class ReportFileService
{
    public const TYPE_PERSONAL = 'personal';
    public const TYPE_MANAGER  = 'manager';

    public static function pdfDir(bool $override = false): string
    {
        return PROJECT_ROOT . ($override ? '/assessments/override/pdf/' : '/assessments/pdf/');
    }

    /**
     * The pattern title printed on the report: the coach's pattern for a validated version, else the
     * preference pattern. Mirrors the $report_pattern logic in template-report.php.
     */
    public static function patternTitle($assessmentResults, bool $override = false, $coachOverrideId = ''): string
    {
        if (empty($assessmentResults)) {
            return '';
        }

        if ($override) {
            $overrides = $assessmentResults->coachOverrides ?? [];
            if (empty($overrides)) {
                return '';
            }
            $picked = $overrides[0];
            if (!empty($coachOverrideId)) {
                foreach ($overrides as $co) {
                    if (isset($co->id) && (string) $co->id === (string) $coachOverrideId) {
                        $picked = $co;
                        break;
                    }
                }
            }
            $title = $picked->patternTitle ?? '';
        } else {
            $title = $assessmentResults->preferencePatternTitle ?? '';
        }

        return ucwords(strtolower(trim((string) $title)));
    }

    /**
     * Turn free text into a file-name segment: letters and digits joined by hyphens.
     */
    public static function segment(string $text): string
    {
        $text = preg_replace('/[^\p{L}\p{N}]+/u', '-', trim($text));
        return trim((string) $text, '-');
    }

    /**
     * Build the new report file name.
     */
    public static function buildName($assessment, string $patternTitle, ?int $version = null, bool $manager = false): string
    {
        $parts = [(string) (int) $assessment->assessment_id];

        $pattern = self::segment($patternTitle);
        if ($pattern !== '') {
            $parts[] = $pattern;
        }

        $name = self::segment(ucfirst((string) get_assessment_participant_name($assessment)));
        if ($name !== '') {
            $parts[] = $name;
        }

        $parts[] = date('m-d-Y', strtotime($assessment->created_at));

        $fileName = implode('-', $parts);
        if ($manager) {
            $fileName .= '-Manager-Report';
        }
        if (!empty($version)) {
            $fileName .= '-v' . (int) $version;
        }

        return $fileName . '.pdf';
    }

    /**
     * The name format used before the pattern title was added (as the API built it).
     */
    public static function legacyName($assessment, ?int $version = null, bool $manager = false): string
    {
        $participantName = ucfirst((string) get_assessment_participant_name($assessment));
        $fileName = $assessment->assessment_id . '-' . trim(str_replace(' ', '-', $participantName)) . '-' . date('m-d-Y', strtotime($assessment->created_at));
        if ($manager) {
            $fileName .= '-Manager-Report';
        }
        if (!empty($version)) {
            $fileName .= '-v' . (int) $version;
        }
        return $fileName . '.pdf';
    }

    /**
     * Find an existing ORIGINAL report file (personal or manager). Returns the file name or ''.
     */
    public static function findOriginal($assessment, string $type = self::TYPE_PERSONAL): string
    {
        $manager = ($type === self::TYPE_MANAGER);
        $dir     = self::pdfDir(false);
        $column  = $manager ? 'manager_pdf_filename' : 'pdf_filename';

        $stored = (string) ($assessment->{$column} ?? '');
        if ($stored !== '' && is_file($dir . $stored)) {
            return $stored;
        }

        $legacy = self::legacyName($assessment, null, $manager);
        if (is_file($dir . $legacy)) {
            return $legacy;
        }

        return self::searchDisk($dir, (int) $assessment->assessment_id, null, $manager);
    }

    /**
     * Find an existing VALIDATED report file for a review row. Returns the file name or ''.
     */
    public static function findVersion($assessment, $review, string $type = self::TYPE_PERSONAL): string
    {
        if (empty($review)) {
            return '';
        }
        $manager = ($type === self::TYPE_MANAGER);
        $dir     = self::pdfDir(true);
        $column  = $manager ? 'manager_pdf_filename' : 'pdf_filename';

        $stored = (string) ($review->{$column} ?? '');
        if ($stored !== '' && is_file($dir . $stored)) {
            return $stored;
        }

        $version = !empty($review->version) ? (int) $review->version : null;
        if (empty($version)) {
            return '';
        }

        $legacy = self::legacyName($assessment, $version, $manager);
        if (is_file($dir . $legacy)) {
            return $legacy;
        }

        return self::searchDisk($dir, (int) $assessment->assessment_id, $version, $manager);
    }

    /**
     * Last-resort disk search: {id}-*.pdf with the right manager / version ending.
     */
    public static function searchDisk(string $dir, int $assessmentId, ?int $version, bool $manager): string
    {
        if ($assessmentId <= 0) {
            return '';
        }
        $matches = glob($dir . $assessmentId . '-*.pdf') ?: [];
        foreach ($matches as $path) {
            $file = basename($path);
            // The name must follow the ID directly: "1-208344-..." is not assessment 1's file.
            if (!preg_match('/^' . $assessmentId . '-\D/', $file)) {
                continue;
            }
            $isManager   = (bool) preg_match('/-Manager-Report(-v\d+)?\.pdf$/i', $file);
            $fileVersion = preg_match('/-v(\d+)\.pdf$/i', $file, $m) ? (int) $m[1] : null;
            if ($isManager === $manager && $fileVersion === $version) {
                return $file;
            }
        }
        return '';
    }

    /**
     * The report the recipients should see right now (the released version), as an absolute path.
     * Validated access level → the active review's file; otherwise the original. Returns '' if none.
     */
    public static function releasedPath($assessment, string $type = self::TYPE_PERSONAL): string
    {
        if (($assessment->access_level ?? '') === 'validated') {
            $review = AssessmentReviewModel::where('assessment_id', $assessment->assessment_id)
                ->where('is_active', 1)
                ->orderBy('id', 'desc')
                ->first();
            $file = self::findVersion($assessment, $review, $type);
            if ($file !== '') {
                return self::pdfDir(true) . $file;
            }
        }

        $file = self::findOriginal($assessment, $type);
        return $file !== '' ? self::pdfDir(false) . $file : '';
    }
}
