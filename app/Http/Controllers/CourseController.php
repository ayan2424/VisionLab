<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCourseRequest;
use App\Http\Requests\UpdateCourseRequest;
use App\Models\Course;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class CourseController extends Controller
{
    public function index()
    {
        $user = Auth::user();

        if ($user->isAdmin()) {
            $courses = Course::with('instructor')->withCount('students')->latest()->paginate(12);
        } elseif ($user->isInstructor()) {
            $courses = Course::where('instructor_id', $user->id)->withCount('students')->latest()->paginate(12);
        } else {
            $courses = Course::whereHas('enrollments', function ($q) use ($user) {
                $q->where('student_id', $user->id)->where('status', 'active');
            })->with('instructor')->withCount('students')->latest()->paginate(12);
        }

        return Inertia::render('Courses/Index', compact('courses'));
    }

    public function create()
    {
        $this->authorize('create', Course::class);
        return Inertia::render('Courses/Form');
    }

    public function store(StoreCourseRequest $request)
    {
        $validated = $request->validated();

        $coverPath = null;
        if ($request->hasFile('cover_image')) {
            $coverPath = $request->file('cover_image')->store('covers', 'public');
        }

        $course = Course::create([
            'instructor_id' => Auth::id(),
            'title'         => $validated['title'],
            'description'   => $validated['description'] ?? null,
            'duration'      => $validated['duration'] ?? null,
            'is_active'     => $validated['is_active'] ?? true,
            'allow_marketplace' => $validated['allow_marketplace'] ?? true,
            'start_date'    => $validated['start_date'] ?? null,
            'end_date'      => $validated['end_date'] ?? null,
            'schedule_time' => $validated['schedule_time'] ?? null,
            'notes'         => $validated['notes'] ?? null,
            'cover_image'   => $coverPath,
        ]);

        return redirect()->route('courses.show', $course->slug)
                         ->with('success', 'Course created successfully!');
    }

    public function show(string $slug)
    {
        $course = Course::where('slug', $slug)
                        ->with(['instructor', 'announcements.author', 'assignments', 'modules.lessons', 'modules.quizzes'])
                        ->firstOrFail();

        $user = Auth::user();
        $this->authorize('view', $course);

        $isInstructor = $user->id === $course->instructor_id || $user->isAdmin();
        $isEnrolled   = $course->isEnrolled($user);

        $students  = $course->students()->get();
        $userSubmissions = [];
        $readAnnouncementIds = [];

        if ($user->isStudent()) {
            $submissions = \App\Models\Submission::where('student_id', $user->id)
                ->whereIn('assignment_id', $course->assignments->pluck('id'))
                ->get()
                ->keyBy('assignment_id');

            foreach ($course->assignments as $assignment) {
                $userSubmissions[$assignment->id] = $submissions->get($assignment->id);
            }
            $readAnnouncementIds = \App\Models\AnnouncementRead::where('user_id', $user->id)
                ->whereIn('announcement_id', $course->announcements->pluck('id'))
                ->pluck('announcement_id')
                ->toArray();
        }

        $tab = request('tab', 'stream');

        return Inertia::render('Courses/Show', compact(
            'course', 'isInstructor', 'isEnrolled', 'students',
            'userSubmissions', 'readAnnouncementIds', 'tab'
        ));
    }

    public function edit(string $slug)
    {
        $course = Course::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $course);
        return Inertia::render('Courses/Form', compact('course'));
    }

    public function update(UpdateCourseRequest $request, string $slug)
    {
        $course    = Course::where('slug', $slug)->firstOrFail();
        $validated = $request->validated();

        if ($request->hasFile('cover_image')) {
            if ($course->cover_image) Storage::disk('public')->delete($course->cover_image);
            $validated['cover_image'] = $request->file('cover_image')->store('covers', 'public');
        }

        $course->update($validated);

        return redirect()->route('courses.show', $course->slug)
                         ->with('success', 'Course updated successfully!');
    }

    public function destroy(string $slug)
    {
        $course = Course::where('slug', $slug)->firstOrFail();
        $this->authorize('delete', $course);

        if ($course->cover_image) Storage::disk('public')->delete($course->cover_image);
        $course->delete();

        return redirect()->route('courses.index')->with('success', 'Course deleted.');
    }

    public function roster(string $slug)
    {
        $course = Course::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $course);

        $enrollments = $course->enrollments()->active()->with('student:id,name,email,student_id')->paginate(20);
        $invites = \App\Models\CourseInvitation::where('course_id', $course->id)
            ->where('state', 'pending')->latest('updated_at')->get(['id', 'email', 'delivery', 'expires_at']);
        $report = session("roster.$course->id");

        $extensions = \App\Models\Extension::all();

        // Get all students who are NOT enrolled in this course yet
        $enrolledIds = $course->enrollments()->active()->pluck('student_id');
        $availableStudents = \App\Models\User::where('role', 'student')
                                             ->whereNotIn('id', $enrolledIds)
                                             ->get(['id', 'name', 'student_id']);

        $courseExtensionIds = $course->extensions()->pluck('extension_id')->toArray();
        return Inertia::render('Courses/Roster', compact('report', 'invites', 'course', 'enrollments', 'extensions', 'availableStudents', 'courseExtensionIds'));
    }
}
