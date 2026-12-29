@props(['home', 'subtitle' => null, 'links' => []])

@php
    $user = Auth::user();

    $roleLabels = [
        'student'   => 'Student',
        'faculty'   => 'Faculty',
        'osa_staff' => 'OSA staff',
        'admin'     => 'Administrator',
    ];
    $roleLabel = $roleLabels[$user->role] ?? ucfirst(str_replace('_', ' ', (string) $user->role));

    $nameParts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
    $initials = count($nameParts) >= 2
        ? strtoupper(mb_substr($nameParts[0], 0, 1) . mb_substr($nameParts[count($nameParts) - 1], 0, 1))
        : strtoupper(mb_substr((string) $user->name, 0, 2));

    $groupedLinks = [];
    foreach ($links as $link) {
        $groupName = $link['group'] ?? 'NAVIGATION';
        $groupedLinks[$groupName][] = $link;
    }
@endphp

<div
    x-data="sidebarNav"
    @resize.window="handleResize()"
    @keydown.escape.window="handleEscape()"
    @keydown.tab="trapDrawerFocus($event)"
    @keydown.shift.tab="trapDrawerFocus($event)"
    class="sidebar-motion relative z-[60] shrink-0 transition-[width] duration-200 ease-out md:sticky md:top-0 md:h-[100dvh] lg:z-40"
    :class="isDesktop ? (isCollapsed ? 'lg:w-[72px]' : 'lg:w-[264px]') : (isTablet ? 'md:w-[72px]' : 'w-0')"
>
    {{-- Mobile fixed top-left hamburger button --}}
    <button
        type="button"
        x-ref="mobileMenuBtn"
        @click="openMobileDrawer()"
        :aria-expanded="mobileOpen ? 'true' : 'false'"
        aria-label="Open navigation menu"
        class="fixed top-3 left-3 z-40 inline-flex h-11 w-11 items-center justify-center rounded-xl border border-gray-200 bg-white text-gray-700 shadow-sm transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800 md:hidden"
    >
        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
        </svg>
    </button>

    {{-- Backdrop for mobile drawer and tablet expanded overlay --}}
    <div
        x-show="showBackdrop"
        x-cloak
        x-transition.opacity.duration.200ms
        @click="closeBackdrop()"
        aria-hidden="true"
        class="fixed inset-0 z-40 bg-black/50 lg:hidden"
    ></div>

    <aside
        x-ref="sidebarPanel"
        class="sidebar-motion fixed inset-y-0 left-0 z-50 flex h-[100dvh] w-[280px] max-w-[85vw] flex-col border-r border-gray-200 bg-white transition-[width,transform] duration-200 ease-out dark:border-gray-700 dark:bg-gray-900 md:translate-x-0 md:max-w-none lg:static lg:w-full lg:shadow-none"
        :class="{
            '-translate-x-full': isMobile && !mobileOpen,
            'translate-x-0 shadow-xl': isMobile && mobileOpen,
            'md:absolute md:inset-y-0 md:left-0 md:z-50 md:w-[264px] md:shadow-xl': isTablet && tabletExpanded,
            'md:w-[72px]': isTablet && !tabletExpanded,
        }"
    >
        {{-- Pinned Logo Header --}}
        <div class="shrink-0 px-3 pt-4 pb-3" :class="isCollapsed ? 'flex flex-col items-center gap-3' : ''">
            <template x-if="!isCollapsed">
                <div>
                    <div class="flex items-center justify-between gap-2 px-1">
                        <a href="{{ $home }}" class="block min-w-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] rounded-md">
                            <img
                                src="{{ asset('ub-logo-light.png') }}"
                                alt="University of Baguio"
                                draggable="false"
                                class="h-auto w-[150px] max-w-full object-contain dark:hidden"
                            >
                            <img
                                src="{{ asset('ub-logo-dark.png') }}"
                                alt="University of Baguio"
                                draggable="false"
                                class="hidden h-auto w-[150px] max-w-full object-contain dark:block"
                            >
                        </a>

                        {{-- Mobile drawer close button --}}
                        <button
                            type="button"
                            @click="closeMobileDrawer(true)"
                            aria-label="Close navigation menu"
                            class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800 md:hidden"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                            </svg>
                        </button>

                        {{-- Desktop / Tablet collapse button --}}
                        <button
                            type="button"
                            @click="toggleDesktopOrTablet()"
                            :aria-expanded="!isCollapsed ? 'true' : 'false'"
                            aria-label="Collapse sidebar"
                            class="hidden h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800 md:inline-flex"
                        >
                            <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" />
                            </svg>
                        </button>
                    </div>
                    <p class="mt-2 px-1 truncate text-xs muted">{{ $subtitle ?? $roleLabel }}</p>
                </div>
            </template>

            <template x-if="isCollapsed">
                <div class="flex w-full flex-col items-center gap-3">
                    <a href="{{ $home }}" class="block w-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] rounded-md">
                        <img
                            src="{{ asset('ub-logo-light.png') }}"
                            alt="University of Baguio"
                            draggable="false"
                            class="mx-auto h-auto w-full max-w-[48px] object-contain dark:hidden"
                        >
                        <img
                            src="{{ asset('ub-logo-dark.png') }}"
                            alt="University of Baguio"
                            draggable="false"
                            class="mx-auto hidden h-auto w-full max-w-[48px] object-contain dark:block"
                        >
                    </a>
                    <button
                        type="button"
                        @click="toggleDesktopOrTablet()"
                        aria-expanded="false"
                        aria-label="Expand sidebar"
                        class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 text-gray-600 transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800"
                    >
                        <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" />
                        </svg>
                    </button>
                </div>
            </template>
        </div>

        {{-- Scrollable Navigation List --}}
        <nav aria-label="Main navigation" class="flex-1 overflow-y-auto px-3 py-2">
            @foreach ($groupedLinks as $groupLabel => $groupItems)
                <div @class(['mt-4' => ! $loop->first])>
                    <p
                        x-show="!isCollapsed"
                        x-transition.opacity.duration.150ms
                        class="px-3 pb-1.5 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400"
                    >
                        {{ $groupLabel }}
                    </p>
                    @if (! $loop->first)
                        <div
                            x-show="isCollapsed"
                            class="mx-auto my-2.5 h-px w-6 bg-gray-200 dark:bg-gray-700"
                            role="separator"
                        ></div>
                    @endif

                    <div class="space-y-1">
                        @foreach ($groupItems as $link)
                            @php
                                $isActive = request()->routeIs($link['active'] ?? $link['route']);
                                $lbl = strtolower($link['label']);
                            @endphp
                            <a
                                href="{{ route($link['route']) }}"
                                {!! $isActive ? 'aria-current="page"' : '' !!}
                                @click="handleNavClick()"
                                @mouseenter="showTooltip($event, @js($link['label']))"
                                @mouseleave="hideTooltip()"
                                @focus="showTooltip($event, @js($link['label']))"
                                @blur="hideTooltip()"
                                @class([
                                    'group relative flex min-h-[44px] items-center rounded-lg text-sm transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] md:h-10 md:min-h-0',
                                    'bg-gray-100 font-semibold text-gray-900 dark:bg-gray-800 dark:text-gray-100' => $isActive,
                                    'font-medium text-gray-600 hover:bg-gray-100 hover:text-gray-900 dark:text-gray-300 dark:hover:bg-gray-800/80 dark:hover:text-gray-100' => ! $isActive,
                                ])
                                :class="isCollapsed ? 'justify-center px-0' : 'gap-3 px-3'"
                            >
                                @if ($isActive)
                                    <span class="absolute left-0 top-1.5 bottom-1.5 w-[3px] rounded-r bg-[var(--primary)]" aria-hidden="true"></span>
                                @endif
                                <span
                                    @class([
                                        'flex h-5 w-5 shrink-0 items-center justify-center',
                                        'text-[var(--primary)]' => $isActive,
                                        'text-gray-500 group-hover:text-gray-700 dark:text-gray-400 dark:group-hover:text-gray-200' => ! $isActive,
                                    ])
                                    aria-hidden="true"
                                >
                                    @if (Str::contains($lbl, ['dashboard', 'attendance']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" /></svg>
                                    @elseif (Str::contains($lbl, ['readmission archive', 'archive']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z" /></svg>
                                    @elseif (Str::contains($lbl, ['readmission', 'request']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z" /></svg>
                                    @elseif (Str::contains($lbl, ['drop']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M22 10.5h-6m-2.25-4.125a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zM4 19.25a7.5 7.5 0 0113.842-3.87" /></svg>
                                    @elseif (Str::contains($lbl, ['report']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" /></svg>
                                    @elseif (Str::contains($lbl, ['class list']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 006 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 016 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 016-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0018 18a8.967 8.967 0 00-6 2.292m0-14.25v14.25" /></svg>
                                    @elseif (Str::contains($lbl, ['mail', 'email']))
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75" /></svg>
                                    @else
                                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3" /></svg>
                                    @endif
                                </span>
                                <span
                                    x-show="!isCollapsed"
                                    x-transition.opacity.duration.150ms
                                    class="truncate"
                                >
                                    {{ $link['label'] }}
                                </span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </nav>

        {{-- Pinned Account Footer --}}
        <div class="relative shrink-0 border-t border-gray-200 p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] dark:border-gray-700">
            {{-- Profile / Sign out popover --}}
            <div
                x-show="userMenuOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.outside="userMenuOpen = false"
                role="menu"
                class="absolute z-[60] rounded-xl border border-gray-200 bg-white p-1.5 shadow-lg dark:border-gray-700 dark:bg-gray-900"
                :class="isCollapsed ? 'left-[calc(100%+8px)] bottom-3 w-48' : 'left-3 right-3 bottom-[calc(100%+8px)]'"
            >
                <a
                    href="{{ route('profile.edit') }}"
                    role="menuitem"
                    @click="handleNavClick()"
                    @class([
                        'flex items-center gap-2.5 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)]',
                        'bg-gray-100 text-gray-900 dark:bg-gray-800 dark:text-gray-100' => request()->routeIs('profile.*'),
                        'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800' => ! request()->routeIs('profile.*'),
                    ])
                >
                    Profile
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button
                        type="submit"
                        role="menuitem"
                        class="flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-left text-sm font-medium text-gray-700 transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:text-gray-200 dark:hover:bg-gray-800"
                    >
                        Sign out
                    </button>
                </form>
            </div>

            {{-- Expanded footer: User card + 44px square theme toggle --}}
            <div x-show="!isCollapsed" class="flex items-center gap-2">
                <button
                    type="button"
                    @click.stop="userMenuOpen = !userMenuOpen"
                    :aria-expanded="userMenuOpen ? 'true' : 'false'"
                    aria-haspopup="menu"
                    class="flex min-w-0 flex-1 items-center gap-2.5 rounded-xl bg-gray-50 px-2.5 py-2 text-left transition-colors hover:bg-gray-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:bg-gray-800/60 dark:hover:bg-gray-800"
                >
                    <span class="relative inline-flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full bg-gray-200 text-xs font-semibold text-gray-700 dark:bg-gray-700 dark:text-gray-200">
                        <span>{{ $initials }}</span>
                        @if ($user->avatar_url)
                            <img
                                src="{{ $user->avatar_url }}"
                                alt="{{ $user->name }}"
                                referrerpolicy="no-referrer"
                                class="absolute inset-0 h-full w-full rounded-full object-cover"
                                x-show="!avatarFailed"
                                x-on:error="avatarFailed = true"
                            >
                        @endif
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $user->name }}</span>
                        <span class="block truncate text-xs muted">{{ $roleLabel }}</span>
                    </span>
                </button>

                <x-theme-toggle class="!h-11 !w-11 !p-0 shrink-0 rounded-xl" />
            </div>

            {{-- Collapsed footer: 44px theme toggle above 36px avatar --}}
            <div x-show="isCollapsed" class="flex flex-col items-center gap-2.5">
                <x-theme-toggle class="!h-11 !w-11 !p-0 rounded-xl" />

                <button
                    type="button"
                    @click.stop="userMenuOpen = !userMenuOpen"
                    :aria-expanded="userMenuOpen ? 'true' : 'false'"
                    aria-haspopup="menu"
                    aria-label="Account menu"
                    class="relative inline-flex h-9 w-9 shrink-0 items-center justify-center overflow-hidden rounded-full bg-gray-200 text-xs font-semibold text-gray-700 transition-colors hover:ring-2 hover:ring-gray-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ring)] dark:bg-gray-700 dark:text-gray-200 dark:hover:ring-gray-600"
                >
                    <span>{{ $initials }}</span>
                    @if ($user->avatar_url)
                        <img
                            src="{{ $user->avatar_url }}"
                            alt="{{ $user->name }}"
                            referrerpolicy="no-referrer"
                            class="absolute inset-0 h-full w-full rounded-full object-cover"
                            x-show="!avatarFailed"
                            x-on:error="avatarFailed = true"
                        >
                    @endif
                </button>
            </div>
        </div>
    </aside>

    {{-- Fixed tooltip for collapsed rail (never clipped by nav overflow) --}}
    <div
        x-show="tooltip.show && isCollapsed && !isMobile"
        x-cloak
        role="tooltip"
        class="pointer-events-none fixed z-[60] -translate-y-1/2 whitespace-nowrap rounded-md bg-gray-900 px-2.5 py-1.5 text-xs font-semibold text-white shadow-md dark:border dark:border-gray-700 dark:bg-gray-800"
        :style="`top: ${tooltip.top}px; left: ${tooltip.left}px;`"
        x-text="tooltip.text"
    ></div>
</div>
