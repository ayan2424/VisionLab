<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class RosterImport
{
    public function __construct(private CourseInvitations $invitations) {}

    public function process(UploadedFile $file, Course $course, bool $preview): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        try {
            $header = array_map(fn ($s) => strtolower(trim((string) $s)), fgetcsv($handle, escape: '') ?: []);
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            $emailIndex = array_search('email', $header, true);
            $roleIndex = array_search('role', $header, true);
            if ($emailIndex === false || count(array_unique($header)) !== count($header)) {
                throw ValidationException::withMessages(['csv_file' => 'Include an email header and unique column names.']);
            }
            $rows = [];
            while (($row = fgetcsv($handle, escape: '')) !== false) {
                if (count($rows) >= 500) {
                    throw ValidationException::withMessages(['csv_file' => 'Use at most 500 students per file.']);
                }
                $rows[] = $row;
            }
            if (! $rows) {
                throw ValidationException::withMessages(['csv_file' => 'No students found.']);
            }
        } finally {
            fclose($handle);
        }

        $results = $seen = [];
        foreach ($rows as $index => $row) {
            $email = strtolower(trim($row[$emailIndex] ?? ''));
            $role = $roleIndex === false ? '' : strtolower(trim($row[$roleIndex] ?? ''));
            if (count($row) !== count($header)) {
                $state = 'column mismatch';
            } elseif (! in_array($role, ['', 'student'], true)) {
                $state = 'student role required';
            } elseif (isset($seen[$email])) {
                $state = 'duplicate';
            } else {
                $seen[$email] = true;
                $state = $this->invitations->send($course, $email, false, $preview);
            }
            $results[] = ['row' => $index + 2, 'result' => $state];
        }
        $counts = array_count_values(array_column($results, 'result'));
        if (! $preview) {
            AuditService::log('course.import', 'Course', $course->id, newState: $counts);
        }

        return compact('results','counts','preview');
    }
}
