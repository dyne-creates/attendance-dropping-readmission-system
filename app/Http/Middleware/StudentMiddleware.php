<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StudentMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->role !== 'student') {
            return redirect()->route(match ($request->user()?->role) {
                'faculty' => 'faculty.dashboard',
                'osa_staff' => 'osa.dashboard',
                'admin' => 'admin.osa-accounts.index',
                default => 'profile.edit',
            });
        }

        $student = $request->user()->student;

        if (
            $student !== null
            && $request->user()->policy_accepted_at !== null
            && ! $request->routeIs('student.dashboard', 'student.guardian-email.store', 'student.honorifics.store')
            && (
                blank($student->honorifics)
                || ! $student->guardians()
                    ->whereNotNull('full_name')
                    ->where('full_name', '<>', '')
                    ->whereNotNull('relationship')
                    ->where('relationship', '<>', '')
                    ->whereNotNull('email')
                    ->where('email', '<>', '')
                    ->whereNotNull('phone_number')
                    ->where('phone_number', '<>', '')
                    ->exists()
            )
        ) {
            return redirect()->route('student.dashboard')
                ->with('info', 'Complete your honorific and parent or guardian information before continuing.');
        }

        return $next($request);
    }
}
