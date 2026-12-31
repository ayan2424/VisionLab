<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreContactRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class ContactController extends Controller
{
    public function index()
    {
        return \Inertia\Inertia::render('Admin/Inquiries', [
            'inquiries' => \Illuminate\Support\Facades\DB::table('contact_inquiries')->latest('id')->paginate(20),
        ]);
    }

    public function submit(StoreContactRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $receipt = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\DB::table('contact_inquiries')->insert($validated + [
            'receipt' => $receipt, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $recipient = (string) config('mail.from.address', '');

        if ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            try {
                $body = implode("\n", [
                    'New VisionLab Campus Pilot Request',
                    '----------------------------------',
                    'Name: ' . $validated['name'],
                    'Email: ' . $validated['email'],
                    'Institution: ' . $validated['institution'],
                    'Role: ' . ($validated['role'] ?? 'unspecified'),
                    'Cohort Size: ' . ($validated['cohort_size'] ?? 'unspecified'),
                    '',
                    'Message:',
                    $validated['message'],
                ]);

                Mail::raw($body, static function ($message) use ($recipient, $validated): void {
                    $message
                        ->to($recipient)
                        ->replyTo($validated['email'], $validated['name'])
                        ->subject('[VisionLab Pilot] ' . $validated['institution']);
                });
                if (!in_array(config('mail.default'), ['log', 'array'], true)) {
                    \Illuminate\Support\Facades\DB::table('contact_inquiries')->where('receipt', $receipt)
                        ->update(['sent_at' => now(), 'updated_at' => now()]);
                }
            } catch (Throwable $exception) {
                Log::warning('Campus inquiry saved. Mail delivery failed.', ['receipt' => $receipt]);
            }
        }

        return redirect()
            ->route('contact')
            ->with('status', "Request received. Your reference is {$receipt}.");
    }
}
