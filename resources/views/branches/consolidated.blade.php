@extends('layouts.app')

@section('title', 'Matawi Yote | MAUZO SHEET')

@section('page-title')
    <h1 class="text-xl md:text-2xl font-bold text-gray-900 pl-3">Matawi Yote — Muhtasari wa Biashara</h1>
@endsection

@section('content')
@php
    $t = $report['totals'];
    $s = $t['sections'];
    $rows = $report['branches'];
    $fmt = fn ($v) => number_format((float) ($v ?? 0), 0);
    $fmtTzs = fn ($v) => 'TZS ' . number_format((float) ($v ?? 0), 0);
@endphp
<div class="max-w-7xl mx-auto space-y-4 md:space-y-5">

    {{-- ============================================================
         FLASH MESSAGES
    ============================================================ --}}
    @if(session('success'))
        <div class="flex items-start gap-3 bg-emerald-50 border border-emerald-200 text-emerald-900 rounded-lg px-4 py-3 text-sm">
            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
            </svg>
            <span>{{ session('success') }}</span>
        </div>
    @endif
    @if(session('error'))
        <div class="flex items-start gap-3 bg-red-50 border border-red-200 text-red-900 rounded-lg px-4 py-3 text-sm">
            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <span>{{ session('error') }}</span>
        </div>
    @endif

    {{-- ============================================================
         A. HEADER BAND
    ============================================================ --}}
    <div class="relative rounded-xl overflow-hidden bg-gradient-to-r from-emerald-800 via-emerald-700 to-emerald-600">
        <div class="absolute inset-0 opacity-[0.08]" style="background-image: radial-gradient(circle at 1px 1px, white 1px, transparent 0); background-size: 18px 18px;"></div>
        <div class="absolute -top-10 -right-10 w-36 h-36 rounded-full bg-emerald-300/20 blur-3xl pointer-events-none"></div>

        <div class="relative px-4 sm:px-5 md:px-6 py-4 md:py-5">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3 sm:gap-4">
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex items-center justify-center w-9 h-9 rounded-lg bg-white/15 text-white flex-shrink-0">
                            <i class="fas fa-layer-group text-sm"></i>
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-base sm:text-lg md:text-xl font-bold text-white truncate">Muhtasari wa Matawi Yote</h2>
                            <p class="text-[11px] md:text-xs text-emerald-100/90 mt-0.5 leading-snug">
                                Ripoti ya jumla ya matawi yote kwa kipindi kilichochaguliwa.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:flex-shrink-0">
                    {{-- Safe back-link: tries common route names, falls back to plain URL --}}
                    @if(Route::has('branches.index'))
                        <a href="{{ route('branches.index') }}"
                           class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                            <i class="fas fa-code-branch text-[11px]"></i>
                            <span>Matawi</span>
                        </a>
                    @elseif(Route::has('matawi.index'))
                        <a href="{{ route('matawi.index') }}"
                           class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                            <i class="fas fa-code-branch text-[11px]"></i>
                            <span>Matawi</span>
                        </a>
                    @elseif(Route::has('matawi'))
                        <a href="{{ route('matawi') }}"
                           class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                            <i class="fas fa-code-branch text-[11px]"></i>
                            <span>Matawi</span>
                        </a>
                    @else
                        <a href="{{ url('/matawi') }}"
                           class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                            <i class="fas fa-code-branch text-[11px]"></i>
                            <span>Matawi</span>
                        </a>
                    @endif
                </div>
            </div>

            {{-- KPI strip --}}
            <div class="mt-3.5 md:mt-4 grid grid-cols-1 sm:grid-cols-3 gap-2 md:gap-2.5">
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-calendar-day text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Kuanzia</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">{{ $from->format('d/m/Y') }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-calendar-check text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Mpaka</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">{{ $to->format('d/m/Y') }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-store text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Matawi</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ count($rows) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ============================================================
         B. PERIOD FILTER
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                <i class="fas fa-filter text-xs"></i>
            </div>
            <div class="min-w-0">
                <h3 class="font-semibold text-gray-900 text-sm">Chagua Kipindi</h3>
                <p class="text-[11px] text-gray-500">Bainisha tarehe za kuanzia na mpaka</p>
            </div>
        </div>
        <div class="p-4 md:p-5">
            <form method="GET" action="{{ route('matawi-yote') }}" class="flex flex-col sm:flex-row gap-2.5 sm:items-end">
                <div class="flex-1 min-w-0">
                    <label for="from" class="block text-[11px] font-semibold text-gray-700 mb-1">Kuanzia</label>
                    <input type="date" id="from" name="from" value="{{ $from->format('Y-m-d') }}"
                           class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                </div>
                <div class="flex-1 min-w-0">
                    <label for="to" class="block text-[11px] font-semibold text-gray-700 mb-1">Mpaka</label>
                    <input type="date" id="to" name="to" value="{{ $to->format('Y-m-d') }}"
                           class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                </div>
                <button type="submit"
                        class="h-10 inline-flex items-center justify-center gap-2 bg-emerald-800 hover:bg-emerald-900 text-white px-5 rounded-lg text-sm font-semibold transition-colors">
                    <i class="fas fa-eye text-xs"></i>
                    <span>Tazama</span>
                </button>
            </form>
            <p class="text-[11px] text-gray-500 mt-3 flex items-start gap-1.5">
                <svg class="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span>Matawi Yote ni muhtasari wa ripoti tu — mauzo, manunuzi na miamala mingine hurekodiwa kwenye tawi husika.</span>
            </p>
        </div>
    </div>

    {{-- ============================================================
         C. MUHTASARI WA BIASHARA — summary stat cards
    ============================================================ --}}
    <div>
        <div class="flex items-center gap-2 mb-2.5 px-1">
            <span class="w-1 h-4 rounded-full bg-emerald-600"></span>
            <h2 class="font-semibold text-gray-900 text-sm">Muhtasari wa Biashara</h2>
        </div>
        <div class="grid grid-cols-1 xs:grid-cols-2 lg:grid-cols-3 gap-2.5 md:gap-3">
            @php
                $statCards = [
                    ['label' => 'Mauzo (kipindi)', 'value' => $fmtTzs($s['mauzo']['period']), 'icon' => 'fa-shopping-cart', 'tone' => 'emerald', 'color' => 'text-gray-900'],
                    ['label' => 'Faida (kipindi)', 'value' => $fmtTzs($s['faida']['period']), 'icon' => 'fa-chart-line', 'tone' => 'emerald', 'color' => $s['faida']['period'] < 0 ? 'text-red-600' : 'text-emerald-700'],
                    ['label' => 'Madeni ya Wateja', 'value' => $fmtTzs($s['madeni']['customer_outstanding']), 'icon' => 'fa-hand-holding-usd', 'tone' => 'red', 'color' => 'text-gray-900'],
                    ['label' => 'Capital', 'value' => $fmtTzs($s['capital']['total']), 'icon' => 'fa-coins', 'tone' => 'indigo', 'color' => 'text-gray-900'],
                    ['label' => 'Bidhaa (aina)', 'value' => $fmt($s['bidhaa']['count']), 'icon' => 'fa-boxes', 'tone' => 'sky', 'color' => 'text-gray-900'],
                    ['label' => 'Matumizi (kipindi)', 'value' => $fmtTzs($s['matumizi']['period']), 'icon' => 'fa-receipt', 'tone' => 'amber', 'color' => 'text-gray-900'],
                ];
                $toneMap = [
                    'emerald' => 'bg-emerald-50 text-emerald-700',
                    'red'     => 'bg-red-50 text-red-700',
                    'indigo'  => 'bg-indigo-50 text-indigo-700',
                    'sky'     => 'bg-sky-50 text-sky-700',
                    'amber'   => 'bg-amber-50 text-amber-700',
                ];
            @endphp
            @foreach($statCards as $card)
            <div class="bg-white rounded-xl border border-gray-200 p-3.5 hover:shadow-md transition-shadow">
                <div class="flex items-start gap-2.5">
                    <span class="inline-flex items-center justify-center w-8 h-8 rounded-lg {{ $toneMap[$card['tone']] }} flex-shrink-0">
                        <i class="fas {{ $card['icon'] }} text-xs"></i>
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="text-[10px] font-semibold uppercase tracking-wider text-gray-500 leading-tight">{{ $card['label'] }}</div>
                        <div class="mt-1 text-sm md:text-base font-bold tabular-nums break-words {{ $card['color'] }}">{{ $card['value'] }}</div>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>

    {{-- ============================================================
         D. WINDOWED SECTIONS — Leo / Mwezi / Kipindi
    ============================================================ --}}
    @php
        $windowRows = [
            ['Mauzo',   $s['mauzo'],   'emerald', 'fa-shopping-cart'],
            ['Faida',   $s['faida'],   'green',   'fa-chart-line'],
            ['Manunuzi',$s['manunuzi'],'blue',    'fa-truck'],
            ['Matumizi',$s['matumizi'],'amber',   'fa-receipt'],
        ];
        $windowToneMap = [
            'emerald' => 'bg-emerald-500',
            'green'   => 'bg-green-500',
            'blue'    => 'bg-blue-500',
            'amber'   => 'bg-amber-500',
        ];
    @endphp
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 md:gap-4">
        @foreach($windowRows as [$label, $vals, $color, $icon])
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
                <span class="w-1.5 h-4 rounded-full {{ $windowToneMap[$color] }}"></span>
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-gray-50 text-gray-600 flex-shrink-0">
                    <i class="fas {{ $icon }} text-[11px]"></i>
                </span>
                <h3 class="font-semibold text-gray-900 text-sm">{{ $label }}</h3>
            </div>
            <div class="divide-y divide-gray-100">
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Leo</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($vals['today']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Mwezi huu</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($vals['month']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5 bg-gray-50/60">
                    <span class="text-xs font-semibold text-gray-800">Kipindi kilichochaguliwa</span>
                    <span class="text-sm font-bold tabular-nums text-gray-900">{{ $fmtTzs($vals['period']) }}</span>
                </div>
            </div>
        </div>
        @endforeach
    </div>

    {{-- ============================================================
         E. MADENI
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
            <span class="w-1.5 h-4 rounded-full bg-red-400"></span>
            <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-red-50 text-red-600 flex-shrink-0">
                <i class="fas fa-hand-holding-usd text-[11px]"></i>
            </span>
            <h3 class="font-semibold text-gray-900 text-sm">Madeni</h3>
        </div>
        <div class="divide-y divide-gray-100">
            <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                <span class="text-xs text-gray-600">Madeni ya wateja yanayodaiwa (baki)</span>
                <span class="text-sm font-bold tabular-nums text-gray-900">{{ $fmtTzs($s['madeni']['customer_outstanding']) }}</span>
            </div>
            <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                <span class="text-xs text-gray-600">Madeni ya wasambazaji (baki ya manunuzi)</span>
                <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($s['madeni']['supplier_outstanding']) }}</span>
            </div>
            <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                <span class="text-xs text-gray-600">Marejesho ya madeni — leo</span>
                <span class="text-xs tabular-nums text-gray-900">{{ $fmtTzs($s['madeni']['repayments']['today']) }}</span>
            </div>
            <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                <span class="text-xs text-gray-600">Marejesho ya madeni — mwezi huu</span>
                <span class="text-xs tabular-nums text-gray-900">{{ $fmtTzs($s['madeni']['repayments']['month']) }}</span>
            </div>
            <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                <span class="text-xs text-gray-600">Marejesho ya madeni — kipindi</span>
                <span class="text-xs tabular-nums text-gray-900">{{ $fmtTzs($s['madeni']['repayments']['period']) }}</span>
            </div>
        </div>
        <div class="px-4 md:px-5 py-2.5 border-t border-gray-100">
            <p class="text-[11px] text-gray-500 flex items-start gap-1.5">
                <svg class="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span>Baki ni deni linalodaiwa sasa hivi, si jumla ya miamala ya kihistoria.</span>
            </p>
        </div>
    </div>

    {{-- ============================================================
         F. CAPITAL + BIDHAA
    ============================================================ --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 md:gap-4">
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
                <span class="w-1.5 h-4 rounded-full bg-indigo-400"></span>
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-indigo-50 text-indigo-600 flex-shrink-0">
                    <i class="fas fa-coins text-[11px]"></i>
                </span>
                <h3 class="font-semibold text-gray-900 text-sm">Capital (kwa bei ya kununua)</h3>
            </div>
            <div class="divide-y divide-gray-100">
                @foreach($rows as $row)
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600 flex items-center gap-1.5 min-w-0">
                        <span class="truncate">{{ $row['name'] }}</span>
                        @if($row['is_default'])
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-semibold bg-emerald-100 text-emerald-700 flex-shrink-0">Msingi</span>
                        @endif
                    </span>
                    <span class="text-xs font-medium tabular-nums text-gray-900 flex-shrink-0">{{ $fmtTzs($row['capital']) }}</span>
                </div>
                @endforeach
                <div class="flex items-center justify-between px-4 md:px-5 py-3 bg-emerald-50/60">
                    <span class="text-xs font-bold text-gray-900">Matawi Yote</span>
                    <span class="text-sm font-bold tabular-nums text-gray-900">{{ $fmtTzs($s['capital']['total']) }}</span>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
                <span class="w-1.5 h-4 rounded-full bg-sky-400"></span>
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-sky-50 text-sky-600 flex-shrink-0">
                    <i class="fas fa-boxes text-[11px]"></i>
                </span>
                <h3 class="font-semibold text-gray-900 text-sm">Bidhaa na Stock</h3>
            </div>
            <div class="divide-y divide-gray-100">
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Bidhaa zote (safu za matawi)</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmt($s['bidhaa']['count']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Bidhaa za kipekee (jina/aina/kipimo)</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmt($s['bidhaa']['unique_count']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Jumla ya idadi (stock)</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmt($s['bidhaa']['total_quantity']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Thamani kwa bei ya kununua</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($s['bidhaa']['stock_value_cost']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Thamani kwa bei ya kuuza</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($s['bidhaa']['stock_value_sale']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Zilizo karibu kuisha (low stock)</span>
                    <span class="text-xs font-medium tabular-nums text-amber-700">{{ $fmt($s['bidhaa']['low_stock']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Zilizoisha (out of stock)</span>
                    <span class="text-xs font-medium tabular-nums text-red-700">{{ $fmt($s['bidhaa']['out_stock']) }}</span>
                </div>
            </div>
        </div>
    </div>

    {{-- ============================================================
         G. MANUNUZI ZIADA + MENGINEYO
    ============================================================ --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 md:gap-4">
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
                <span class="w-1.5 h-4 rounded-full bg-blue-400"></span>
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-blue-50 text-blue-600 flex-shrink-0">
                    <i class="fas fa-truck text-[11px]"></i>
                </span>
                <h3 class="font-semibold text-gray-900 text-sm">Manunuzi — Ziada</h3>
            </div>
            <div class="divide-y divide-gray-100">
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Idadi ya manunuzi (kipindi)</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmt($s['manunuzi']['count_period']) }}</span>
                </div>
                <div class="flex items-center justify-between px-4 md:px-5 py-2.5">
                    <span class="text-xs text-gray-600">Baki la kulipa wasambazaji</span>
                    <span class="text-xs font-medium tabular-nums text-gray-900">{{ $fmtTzs($s['manunuzi']['supplier_outstanding']) }}</span>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
                <span class="w-1.5 h-4 rounded-full bg-purple-400"></span>
                <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-purple-50 text-purple-600 flex-shrink-0">
                    <i class="fas fa-wallet text-[11px]"></i>
                </span>
                <h3 class="font-semibold text-gray-900 text-sm">Mapato Mengine</h3>
            </div>
            <div class="px-4 md:px-5 py-3">
                <div class="flex items-center justify-between">
                    <span class="text-xs text-gray-600">Kipindi kilichochaguliwa</span>
                    <span class="text-sm font-bold tabular-nums text-gray-900">{{ $fmtTzs($s['mengineyo']['period']) }}</span>
                </div>
                <p class="text-[11px] text-gray-500 mt-2.5 flex items-start gap-1.5">
                    <svg class="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <span>Faida huhesabiwa kama mauzo kutoa gharama ya bidhaa, kuongeza faida ya marejesho ya madeni (FIFO), kutoa matumizi.</span>
                </p>
            </div>
        </div>
    </div>

    {{-- ============================================================
         H. BRANCH COMPARISON
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-2.5">
            <span class="w-1.5 h-4 rounded-full bg-teal-400"></span>
            <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-teal-50 text-teal-600 flex-shrink-0">
                <i class="fas fa-balance-scale text-[11px]"></i>
            </span>
            <h3 class="font-semibold text-gray-900 text-sm">Ulinganisho wa Matawi</h3>
        </div>

        {{-- Desktop table --}}
        <div class="hidden md:block overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-600 bg-gray-50 border-b border-gray-200">
                        <th class="py-2.5 pl-5 pr-4 font-semibold text-[10px] uppercase tracking-wider">Kipengele</th>
                        @foreach($rows as $row)
                        <th class="py-2.5 px-3 font-semibold text-[10px] uppercase tracking-wider text-right whitespace-nowrap">{{ $row['name'] }}</th>
                        @endforeach
                        <th class="py-2.5 pl-3 pr-5 font-bold text-[10px] uppercase tracking-wider text-gray-900 text-right whitespace-nowrap bg-emerald-50/40">Matawi Yote</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @php
                        $compareRows = [
                            ['Mauzo', fn ($r) => $fmtTzs($r['sales']), $fmtTzs($s['mauzo']['period'])],
                            ['Madeni (baki ya wateja)', fn ($r) => $fmtTzs($r['customer_debts_outstanding']), $fmtTzs($s['madeni']['customer_outstanding'])],
                            ['Faida', fn ($r) => $fmtTzs($r['profit_period']), $fmtTzs($s['faida']['period'])],
                            ['Capital', fn ($r) => $fmtTzs($r['capital']), $fmtTzs($s['capital']['total'])],
                            ['Bidhaa', fn ($r) => $fmt($r['products']['count']), $fmt($s['bidhaa']['count'])],
                            ['Matumizi', fn ($r) => $fmtTzs($r['expenses']), $fmtTzs($s['matumizi']['period'])],
                        ];
                    @endphp
                    @foreach($compareRows as [$label, $fn, $total])
                    <tr class="hover:bg-emerald-50/30 transition-colors">
                        <td class="py-3 pl-5 pr-4 text-gray-700 font-medium text-xs whitespace-nowrap">{{ $label }}</td>
                        @foreach($rows as $row)
                        <td class="py-3 px-3 text-right tabular-nums text-gray-700 text-xs whitespace-nowrap">{{ $fn($row) }}</td>
                        @endforeach
                        <td class="py-3 pl-3 pr-5 text-right font-bold tabular-nums text-gray-900 text-xs whitespace-nowrap bg-emerald-50/40">{{ $total }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Mobile cards --}}
        <div class="md:hidden divide-y divide-gray-100">
            @php
                $compareRowsMobile = [
                    ['Mauzo', fn ($r) => $fmtTzs($r['sales']), $fmtTzs($s['mauzo']['period'])],
                    ['Madeni (baki ya wateja)', fn ($r) => $fmtTzs($r['customer_debts_outstanding']), $fmtTzs($s['madeni']['customer_outstanding'])],
                    ['Faida', fn ($r) => $fmtTzs($r['profit_period']), $fmtTzs($s['faida']['period'])],
                    ['Capital', fn ($r) => $fmtTzs($r['capital']), $fmtTzs($s['capital']['total'])],
                    ['Bidhaa', fn ($r) => $fmt($r['products']['count']), $fmt($s['bidhaa']['count'])],
                    ['Matumizi', fn ($r) => $fmtTzs($r['expenses']), $fmtTzs($s['matumizi']['period'])],
                ];
            @endphp
            @foreach($compareRowsMobile as [$label, $fn, $total])
            <div class="p-3.5">
                <div class="text-xs font-semibold text-gray-900 mb-2 pb-1.5 border-b border-gray-100">{{ $label }}</div>
                <div class="space-y-1.5">
                    @foreach($rows as $row)
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[11px] text-gray-600 truncate">{{ $row['name'] }}</span>
                        <span class="text-[11px] font-medium tabular-nums text-gray-900 whitespace-nowrap">{{ $fn($row) }}</span>
                    </div>
                    @endforeach
                    <div class="flex items-center justify-between gap-2 pt-1.5 mt-1.5 border-t border-dashed border-gray-200">
                        <span class="text-[11px] font-bold text-gray-900">Matawi Yote</span>
                        <span class="text-xs font-bold tabular-nums text-gray-900 whitespace-nowrap">{{ $total }}</span>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>
</div>
@endsection