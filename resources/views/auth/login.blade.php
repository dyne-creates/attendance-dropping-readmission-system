<x-guest-layout heading="Sign in" subheading="Continue with your University of Baguio Google account.">
    <x-auth-session-status class="mb-5" :status="session('status')" />

    <x-input-error class="mb-5" :messages="$errors->get('google')" />

    <a
        href="{{ route('google.redirect', ['intent' => 'login']) }}"
        class="inline-flex h-[52px] w-full items-center justify-center gap-3 rounded-[10px] border border-[#7C8493] bg-white px-4 text-base font-semibold text-[#111827] shadow-[0_1px_2px_rgba(17,24,39,0.12)] transition-colors hover:bg-[#F9FAFB] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#B91C1C] focus-visible:ring-offset-2 focus-visible:ring-offset-white dark:border-[#6B7280] dark:bg-[#111827] dark:text-[#F9FAFB] dark:shadow-none dark:hover:bg-[#182235] dark:focus-visible:ring-[#EF4444] dark:focus-visible:ring-offset-[#1F2937]"
    >
        <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" />
            <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" />
            <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" />
            <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" />
        </svg>
        <span>Sign in with Google</span>
    </a>

    <div class="mt-5 rounded-[10px] border border-[#E5E7EB] bg-[#F3F4F6] px-4 py-3.5 text-sm leading-normal text-[#374151] dark:border-[#374151] dark:bg-[#111827] dark:text-[#D1D5DB]">
        Use your official University of Baguio Google account. Only authorized UB accounts can access the system.
    </div>

    {{-- TEMPORARY: remove when Google sign-in is fully enabled --}}
    @php($showTestingPasswordLogin = true)
    @if ($showTestingPasswordLogin)
        <div class="mt-6">
            <div class="mb-5 flex items-center gap-3 text-xs text-[#4B5563] dark:text-[#D1D5DB]">
                <span class="h-px flex-1 bg-[#E5E7EB] dark:bg-[#374151]" aria-hidden="true"></span>
                <span class="text-center leading-snug">or sign in with username (testing only)</span>
                <span class="h-px flex-1 bg-[#E5E7EB] dark:bg-[#374151]" aria-hidden="true"></span>
            </div>

            <form method="POST" action="{{ route('login') }}">
                @csrf

                <div>
                    <x-input-label for="username" value="Username" class="text-sm font-medium text-[#111827] dark:text-[#F9FAFB]" />
                    <x-text-input
                        id="username"
                        class="mt-1.5 h-12 rounded-[10px] border-[#7C8493] bg-white px-3.5 text-base text-[#111827] placeholder:text-[#6B7280] focus:border-[#B91C1C] focus:ring-1 focus:ring-[#B91C1C] dark:border-[#4B5563] dark:bg-[#111827] dark:text-[#F9FAFB] dark:placeholder:text-[#9CA3AF] dark:focus:border-[#DC2626] dark:focus:ring-[#DC2626]"
                        type="text"
                        name="username"
                        :value="old('username')"
                        required
                        autofocus
                        autocomplete="username"
                        :aria-invalid="$errors->has('username') ? 'true' : null"
                    />
                    <x-input-error class="mt-2" :messages="$errors->get('username')" />
                </div>

                <div class="mt-4">
                    <x-input-label for="password" value="Password" class="text-sm font-medium text-[#111827] dark:text-[#F9FAFB]" />
                    <x-text-input
                        id="password"
                        class="mt-1.5 h-12 rounded-[10px] border-[#7C8493] bg-white px-3.5 text-base text-[#111827] placeholder:text-[#6B7280] focus:border-[#B91C1C] focus:ring-1 focus:ring-[#B91C1C] dark:border-[#4B5563] dark:bg-[#111827] dark:text-[#F9FAFB] dark:placeholder:text-[#9CA3AF] dark:focus:border-[#DC2626] dark:focus:ring-[#DC2626]"
                        type="password"
                        name="password"
                        required
                        autocomplete="current-password"
                        :aria-invalid="$errors->has('password') ? 'true' : null"
                    />
                    <x-input-error class="mt-2" :messages="$errors->get('password')" />
                </div>

                <div class="mt-3">
                    <label for="remember_me" class="inline-flex min-h-[44px] cursor-pointer items-center gap-2.5">
                        <input id="remember_me" type="checkbox" name="remember" class="check h-4 w-4 rounded border-[#7C8493] dark:border-[#4B5563]">
                        <span class="text-sm text-[#4B5563] dark:text-[#D1D5DB]">Remember me</span>
                    </label>
                </div>

                <x-primary-button class="mt-3 h-12 w-full rounded-[10px] bg-[#B91C1C] text-base font-semibold text-white hover:bg-[#991B1B] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#B91C1C] focus-visible:ring-offset-2 focus-visible:ring-offset-white dark:bg-[#DC2626] dark:hover:bg-[#EF4444] dark:focus-visible:ring-[#EF4444] dark:focus-visible:ring-offset-[#1F2937]">
                    Sign in
                </x-primary-button>
            </form>
        </div>
    @endif
    {{-- END TEMPORARY: remove when Google sign-in is fully enabled --}}

    <p class="mt-4 flex flex-wrap items-center justify-center gap-x-1 text-center text-sm text-[#4B5563] dark:text-[#D1D5DB]">
        <span>Don't have an account?</span>
        <a
            href="{{ route('register') }}"
            class="inline-flex min-h-[44px] items-center rounded px-1 font-semibold text-[#B91C1C] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#B91C1C] focus-visible:ring-offset-2 focus-visible:ring-offset-white dark:text-[#F87171] dark:focus-visible:ring-[#EF4444] dark:focus-visible:ring-offset-[#1F2937]"
        >Sign up</a>
    </p>
</x-guest-layout>
