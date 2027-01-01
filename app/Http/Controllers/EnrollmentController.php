<?php

namespace App\Http\Controllers;

use App\Http\Requests\JoinCourseRequest;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class EnrollmentController extends Controller
{
    public function joinForm()
    {
        return Inertia::render('Enrollments/Join');
    }

    public function joinByCode(JoinCourseRequest $request)
    {
        $validated = $request->validated();

        $course = Course::where('enrollment_code', $validated['enrollment_code'])
                        ->where('is_active', true)
                        ->first();

        if (!$course) {
            return back()->withErrors([
                'enrollment_code' => 'Invalid enrollment code. Please check and try again.',
            ])->withInput();
        }

        $user = Auth::user();

        // Check policy gate
        if (!$user->can('enroll', $course)) {
            return back()->withErrors([
                'enrollment_code' => 'You cannot enroll in this course.',
            ]);
        }

        $existing = Enrollment::where('course_id', $course->id)
                               ->where('student_id', $user->id)
                               ->first();

        if ($existing) {
            if ($existing->status === 'active') {
                return redirect()->route('courses.show', $course->slug)
                                 ->with('info', 'You are already enrolled in this course.');
            }
            // Re-activate dropped enrollment
            $existing->update(['status' => 'active', 'enrolled_at' => now()]);
        } else {
            Enrollment::create([
                'course_id'   => $course->id,
                'student_id'  => $user->id,
                'status'      => 'active',
                'enrolled_at' => now(),
            ]);
        }

        return redirect()->route('courses.show', $course->slug)
                         ->with('success', "Welcome to {$course->title}!");
    }

    public function invite(Request $request, Course $course, \App\Services\CourseInvitations $service)
    {
        $this->authorize('manageStudents', $course);
        $data = $request->validate(['email' => 'required|email|max:255']);
        $result = $service->send($course, $data['email']);
        if (!in_array($result, ['invited', 'pending'], true)) {
            return back()->withErrors(['email' => "Invitation status — $result"]);
        }

        return back()->with('success', "Invitation status — $result. Check the roster for delivery details.");
    }

    public function remove(Course $course, int $studentId)
    {
        $this->authorize('manageStudents', $course);

        Enrollment::where('course_id', $course->id)
                  ->where('student_id', $studentId)
                  ->update(['status' => 'dropped']);

        return back()->with('success', 'Student removed from course.');
    }

    public function addByStudentId(Request $request, Course $course)
    {
        $this->authorize('manageStudents', $course);

        $request->validate([
            'student_id' => 'required|string|exists:users,student_id'
        ], [
            'student_id.exists' => 'No student found with this Student ID.'
        ]);

        $user = User::where('student_id', $request->student_id)->first();

        if (!$user->isStudent()) {
            return back()->withErrors(['student_id' => 'This user is not a student.']);
        }

        $existing = Enrollment::where('course_id', $course->id)
                              ->where('student_id', $user->id)
                              ->first();

        if ($existing) {
            if ($existing->status === 'active') {
                return back()->with('success', 'Student is already enrolled in this course.');
            }
            $existing->update(['status' => 'active', 'enrolled_at' => now()]);
        } else {
            Enrollment::create([
                'course_id'   => $course->id,
                'student_id'  => $user->id,
                'status'      => 'active',
                'enrolled_at' => now(),
            ]);
        }

        \App\Services\AuditService::log('course.enrolled', 'Course', $course->id, newState: ['student_id' => $user->id]);
        return back()->with('success', "Student {$user->name} successfully enrolled.");
    }

    public function importCsv(\App\Http\Requests\ImportEnrollmentCsvRequest $request, Course $course, \App\Services\RosterImport $import)
    {
        $this->authorize('manageStudents', $course);
        $report = $import->process($request->file('csv_file'), $course, $request->boolean('preview'));

        return back()->with("roster.$course->id", $report);
    }
}
