@php
    use Illuminate\Support\Facades\Auth;

    $currentRoute = request()->route()?->getName();
    $navItems = [];

    /* =========================
       Menu Definitions - Optimized for mobile
    ========================= */

    $bossNavItems = [
        ['route' => 'mauzo.index', 'icon' => 'fa-solid fa-cart-shopping', 'label' => 'Mauzo', 'short' => 'MZ', 'section' => 'Muamala'],
        ['route' => 'bidhaa.index', 'icon' => 'fa-solid fa-boxes', 'label' => 'Bidhaa', 'short' => 'BD'],
        ['route' => 'manunuzi.index', 'icon' => 'fa-solid fa-basket-shopping', 'label' => 'Manunuzi', 'short' => 'MN'],
        ['route' => 'madeni.index', 'icon' => 'fa-solid fa-file-invoice-dollar', 'label' => 'Madeni', 'short' => 'DN'],
        ['route' => 'matumizi.index', 'icon' => 'fa-solid fa-money-bill-wave', 'label' => 'Matumizi', 'short' => 'MT'],
        ['route' => 'wateja.index', 'icon' => 'fa-solid fa-users', 'label' => 'Wateja', 'short' => 'WT', 'section' => 'Watu'],
        ['route' => 'masaplaya.index', 'icon' => 'fa-solid fa-truck-fast', 'label' => 'Masaplaya', 'short' => 'MP'],
        ['route' => 'wafanyakazi.index', 'icon' => 'fa-solid fa-user-tie', 'label' => 'Wafanyakazi', 'short' => 'WF'],
        ['route' => 'uchambuzi.index', 'icon' => 'fa-solid fa-chart-line', 'label' => 'Uchambuzi', 'short' => 'UC', 'section' => 'Ripoti na Biashara'],
        ['route' => 'uzalishaji.index', 'icon' => 'fa-solid fa-industry', 'label' => 'Uzalishaji', 'short' => 'UZ'],
        ['route' => 'mengineyo.index', 'icon' => 'fa-solid fa-coins', 'label' => 'Mengineyo', 'short' => 'ME'],
        ['route' => 'branches.index', 'icon' => 'fa-solid fa-building', 'label' => 'Matawi', 'short' => 'TW'],
    ];

    $mfanyakaziNavItems = [
        ['route' => 'mauzo.index', 'icon' => 'fa-solid fa-cart-shopping', 'label' => 'Mauzo', 'short' => 'MZ', 'section' => 'Muamala'],
        ['route' => 'shift.mine', 'icon' => 'fa-solid fa-clock', 'label' => 'Shift Yangu', 'short' => 'SY'],
        ['route' => 'bidhaa.index', 'icon' => 'fa-solid fa-boxes', 'label' => 'Bidhaa', 'short' => 'BD'],
        ['route' => 'manunuzi.index', 'icon' => 'fa-solid fa-basket-shopping', 'label' => 'Manunuzi', 'short' => 'MN'],
        ['route' => 'madeni.index', 'icon' => 'fa-solid fa-file-invoice-dollar', 'label' => 'Madeni', 'short' => 'DN', 'section' => 'Fedha'],
        ['route' => 'matumizi.index', 'icon' => 'fa-solid fa-money-bill-wave', 'label' => 'Matumizi', 'short' => 'MT'],
        ['route' => 'mengineyo.index', 'icon' => 'fa-solid fa-coins', 'label' => 'Mengineyo', 'short' => 'ME'],
        ['route' => 'wateja.index', 'icon' => 'fa-solid fa-users', 'label' => 'Wateja', 'short' => 'WT', 'section' => 'Watu'],
    ];

    /* =========================
       Guard & Role Resolution with Uwezo Support
    ========================= */

    if (Auth::guard('mfanyakazi')->check()) {
        $employee = Auth::guard('mfanyakazi')->user();
        
        // Check if employee has full access (uwezo mkubwa)
        if (isset($employee->uwezo) && $employee->uwezo === 'mkubwa') {
            $navItems = $bossNavItems; // Full access like boss
        } else {
            $navItems = $mfanyakaziNavItems; // Limited access
        }
    } elseif (Auth::check()) {
        $user = Auth::user();
        if (in_array($user->role ?? null, ['boss', 'admin'], true)) {
            $navItems = $bossNavItems;
        }
    }

@endphp

{{-- =========================
     Sidebar Navigation - No Transparency, Proper Alignment
========================= --}}

<div class="flex flex-col h-full">
    {{-- Dashboard Section (for Boss or Mkubwa Employee) --}}
    @if((Auth::check() && Auth::user()?->role === 'boss') || 
         (Auth::guard('mfanyakazi')->check() && Auth::guard('mfanyakazi')->user()->uwezo === 'mkubwa'))
        <div class="mb-1">
            <a href="{{ route('dashboard') }}"
               class="sidebar-item flex items-center px-3 py-2 sm:px-4 sm:py-2 rounded-lg transition-all duration-200
                      {{ $currentRoute === 'dashboard' ? 'active-nav-item' : 'hover:bg-amber-500/10' }}"
               @click="window.innerWidth < 1024 ? closeSidebar() : null">
                <span class="w-6 text-center text-base sm:text-lg md:text-xl flex-shrink-0"><i class="fa-solid fa-house fa-fw"></i></span>
                <span x-show="sidebarOpen || window.innerWidth >= 1024"
                      class="nav-full-label ml-3 sm:ml-4 font-medium text-sm sm:text-base truncate">
                    Dashboard
                </span>
                <span x-show="!(sidebarOpen || window.innerWidth >= 1024)"
                      x-cloak
                      class="nav-short-label ml-2 text-xs font-medium truncate">
                    Dash
                </span>
            </a>
        </div>

        {{-- Divider - SOLID --}}
        <div class="border-t border-amber-500/30 my-1.5"></div>
    @endif

    {{-- Main Menu Items --}}
    <div class="flex-1 space-y-1">
        @php $lastNavSection = null; @endphp
        @foreach ($navItems as $item)
            @if(!empty($item['section']) && $item['section'] !== $lastNavSection)
                @php $lastNavSection = $item['section']; @endphp
                <div class="nav-section-label px-4 pt-3 pb-0.5 text-[11px] font-semibold uppercase tracking-wider text-amber-300/90"
                     x-show="sidebarOpen || window.innerWidth >= 1024">
                    {{ $item['section'] }}
                </div>
            @endif
            <a href="{{ route($item['route']) }}"
               class="sidebar-item flex items-center px-3 py-2 sm:px-4 sm:py-2 rounded-lg transition-all duration-200
                      {{ $currentRoute === $item['route'] ? 'active-nav-item' : 'hover:bg-amber-500/10' }}"
               @click="window.innerWidth < 1024 ? closeSidebar() : null">
                {{-- Font Awesome icon with consistent sizing --}}
                <span class="w-6 text-center text-base sm:text-lg md:text-xl flex-shrink-0"><i class="{{ $item['icon'] }} fa-fw"></i></span>

                {{-- Full label - shown when sidebar is open or on desktop --}}
                <span x-show="sidebarOpen || window.innerWidth >= 1024"
                      class="nav-full-label ml-3 sm:ml-4 font-medium text-sm sm:text-base truncate">
                    {{ $item['label'] }}
                </span>

                {{-- Short label - only shown on mobile when sidebar is collapsed --}}
                <span x-show="!(sidebarOpen || window.innerWidth >= 1024)"
                      x-cloak
                      class="nav-short-label ml-2 text-xs font-medium truncate">
                    {{ $item['short'] ?? $item['label'] }}
                </span>

                {{-- Active indicator --}}
                @if($currentRoute === $item['route'])
                    <span class="ml-auto w-1.5 h-1.5 sm:w-2 sm:h-2 bg-amber-400 rounded-full"></span>
                @endif
            </a>
        @endforeach
    </div>

    {{-- Mobile only: Logout button at bottom --}}
    <div class="mt-auto pt-3 border-t border-white/20 lg:hidden">
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit"
                    class="sidebar-item flex items-center px-3 py-2 sm:px-4 rounded-lg transition-all duration-200 hover:bg-red-700/50 w-full text-left"
                    @click="closeSidebar()">
                <span class="w-6 text-center text-base sm:text-lg flex-shrink-0"><i class="fa-solid fa-right-from-bracket fa-fw"></i></span>
                <span x-show="sidebarOpen"
                      class="nav-full-label ml-3 sm:ml-4 font-medium text-sm sm:text-base">
                    Toka
                </span>
                <span x-show="!sidebarOpen"
                      x-cloak
                      class="nav-short-label ml-2 text-xs font-medium">
                    Toka
                </span>
            </button>
        </form>
    </div>
</div>

{{-- Optional: Add custom CSS for better mobile spacing --}}
@push('styles')
<style>
    /* Better touch targets for mobile */
    @media (max-width: 640px) {
        .sidebar-item {
            min-height: 48px;
            margin: 2px 0;
        }
    }
    
    /* Smooth transitions */
    .sidebar-item {
        transition: all 0.2s ease-in-out;
    }
    
    /* Better spacing for collapsed sidebar */
    @media (max-width: 1023px) {
        [x-cloak] {
            display: none !important;
        }
    }
</style>
@endpush