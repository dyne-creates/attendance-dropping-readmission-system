@php
    $heading    = $attributes->get('heading');
    $subheading = $attributes->get('subheading');
    $width      = $attributes->get('width', 'max-w-[440px]');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('layouts.partials.head', ['title' => ($heading ? $heading.' | ' : '').'ADRS'])
</head>

<body class="min-h-screen bg-[#F3F4F6] text-[#111827] antialiased dark:bg-[#0B1220] dark:text-[#F9FAFB]">

    <div class="relative flex min-h-screen flex-col px-6 py-6">

        <!-- Theme toggle -->
        <header class="flex w-full justify-end sm:absolute sm:right-6 sm:top-6 sm:w-auto">
            <x-theme-toggle class="!h-11 !w-11 !rounded-[10px] !border !border-[#7C8493] !bg-white !p-0 !text-[#111827] shadow-[0_1px_2px_rgba(17,24,39,0.08)] hover:!bg-[#F9FAFB] focus-visible:!outline-none focus-visible:!ring-2 focus-visible:!ring-[#B91C1C] focus-visible:!ring-offset-2 focus-visible:!ring-offset-[#F3F4F6] dark:!border-[#374151] dark:!bg-[#111827] dark:!text-[#E5E7EB] dark:!shadow-none dark:hover:!bg-[#1F2937] dark:focus-visible:!ring-[#EF4444] dark:focus-visible:!ring-offset-[#0B1220]" />
        </header>

        <!-- Main -->
        <main class="flex flex-1 flex-col items-center justify-center py-6">
            <div class="w-full {{ $width }}">

                <!-- University of Baguio Logo -->
                <div class="mb-5 flex justify-center">
                    <img
                        src="{{ asset('ub-logo-light.png') }}"
                        alt="University of Baguio"
                        width="190"
                        height="61"
                        draggable="false"
                        class="h-auto w-[190px] max-w-full object-contain dark:hidden"
                    >
                    <img
                        src="{{ asset('ub-logo-dark.png') }}"
                        alt="University of Baguio"
                        width="190"
                        height="61"
                        draggable="false"
                        class="hidden h-auto w-[190px] max-w-full object-contain dark:block"
                    >
                </div>

                <!-- System Title -->
                <h1 class="mb-6 text-center text-[22px] font-bold leading-[1.3] tracking-tight text-[#111827] min-[400px]:text-[26px] dark:text-white">
                    Attendance, Dropping, and<br>Readmission System
                </h1>

                <!-- Card -->
                <div class="w-full rounded-2xl border border-[#E5E7EB] border-t-4 border-t-[#B91C1C] bg-white p-8 shadow-sm sm:p-9 dark:border-[#374151] dark:border-t-[#DC2626] dark:bg-[#1F2937]">

                    @if ($heading)
                        <div class="mb-6">
                            <h2 class="text-2xl font-bold leading-tight text-[#111827] dark:text-white">{{ $heading }}</h2>

                            @if ($subheading)
                                <p class="mt-2 text-[15px] leading-normal text-[#4B5563] dark:text-[#D1D5DB]">{{ $subheading }}</p>
                            @endif
                        </div>
                    @endif

                    {{ $slot }}

                </div>

                <!-- Footer -->
                <footer class="mt-6 text-center text-[13px] text-[#4B5563] dark:text-[#D1D5DB]">
                    University of Baguio &middot; {{ date('Y') }}
                </footer>

            </div>
        </main>

    </div>

    <script>
        // Revalidate history-restored pages with the server so auth changes take effect.
        window.addEventListener('pageshow', function (event) {
            const navigation = performance.getEntriesByType('navigation')[0];

            if (event.persisted || navigation?.type === 'back_forward') {
                window.location.reload();
            }
        });
    </script>
</body>
</html>
