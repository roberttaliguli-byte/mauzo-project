@extends('layouts.admin')

@section('title', 'Matangazo')
@section('page-title', 'Matangazo na Habari')
@section('page-subtitle', 'Chapisha habari, matangazo na upate zana za kuanzisha — wateja huona kwenye popup na ukurasa wa Habari')

@section('content')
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
    @if($errors->any())
        <div class="flex items-start gap-3 bg-red-50 border border-red-200 text-red-900 rounded-lg px-4 py-3 text-sm">
            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <div class="space-y-1">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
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
                            <i class="fas fa-bullhorn text-sm"></i>
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-base sm:text-lg md:text-xl font-bold text-white truncate">Matangazo / Habari</h2>
                            <p class="text-[11px] md:text-xs text-emerald-100/90 mt-0.5 leading-snug">
                                Picha 1080×1080 zenye caption. Tangazo lililochaguliwa huonekana kama popup mteja anapoingia.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:flex-shrink-0">
                    <a href="{{ route('admin.advertisements.create') }}"
                       class="inline-flex items-center gap-2 bg-white hover:bg-emerald-50 text-emerald-800 px-3.5 py-2 rounded-lg text-xs font-bold shadow-sm transition-colors">
                        <i class="fas fa-plus text-[11px]"></i>
                        <span>Chapisha Tangazo Jipya</span>
                    </a>
                </div>
            </div>

            {{-- KPI strip --}}
            <div class="mt-3.5 md:mt-4 grid grid-cols-1 sm:grid-cols-3 gap-2 md:gap-2.5">
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-bullhorn text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Jumla</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ $advertisements->total() }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-eye text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Zinaonekana</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ $advertisements->where('is_active', true)->count() }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-window-maximize text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Popup</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ $advertisements->where('show_popup', true)->count() }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ============================================================
         B. ADVERTISEMENTS LIST
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-list text-xs"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-gray-900 text-sm">Orodha ya Matangazo</h3>
                    <p class="text-[11px] text-gray-500 truncate">Matangazo yote yaliyochapishwa</p>
                </div>
            </div>
            <span class="inline-flex items-center text-[11px] font-semibold bg-emerald-50 text-emerald-800 rounded-full px-2.5 py-1 flex-shrink-0">
                {{ $advertisements->total() }}
            </span>
        </div>

        {{-- Desktop table --}}
        <div class="hidden md:block overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600 text-left border-b border-gray-200">
                    <tr>
                        <th class="px-5 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Picha</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Caption / Habari</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Popup</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Hali</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Ratiba</th>
                        <th class="px-5 py-2.5 font-semibold text-[10px] uppercase tracking-wider text-right">Vitendo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($advertisements as $ad)
                    <tr class="hover:bg-emerald-50/30 transition-colors align-middle">
                        <td class="px-5 py-3.5">
                            <img src="{{ $ad->image_url }}" alt="" class="w-14 h-14 object-cover rounded-lg border border-gray-200">
                        </td>
                        <td class="px-4 py-3.5 max-w-xs">
                            @if($ad->title)
                                <div class="text-sm font-semibold text-gray-900 truncate">{{ $ad->title }}</div>
                            @endif
                            <div class="text-xs text-gray-600 line-clamp-2">{{ \Illuminate\Support\Str::limit($ad->caption, 140) }}</div>
                            <div class="text-[11px] text-gray-400 mt-1">{{ $ad->created_at?->format('d/m/Y H:i') }} · {{ $ad->creator?->name }}</div>
                        </td>
                        <td class="px-4 py-3.5">
                            @if($ad->show_popup)
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-amber-50 text-amber-800 border border-amber-200 rounded-full px-2 py-0.5 font-semibold">
                                    <i class="fas fa-window-maximize text-[9px]"></i> Popup
                                </span>
                            @else
                                <span class="text-xs text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-4 py-3.5">
                            @if($ad->is_active && $ad->isLive())
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-full px-2 py-0.5 font-semibold">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Inaonekana
                                </span>
                            @elseif($ad->is_active)
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-blue-50 text-blue-800 border border-blue-200 rounded-full px-2 py-0.5 font-semibold">
                                    <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span> Imeratibiwa
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-gray-100 text-gray-600 border border-gray-200 rounded-full px-2 py-0.5 font-semibold">
                                    <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span> Zimefichwa
                                </span>
                            @endif
                        </td>
                        <td class="px-4 py-3.5 text-xs text-gray-600 whitespace-nowrap">
                            @if($ad->starts_at || $ad->ends_at)
                                {{ $ad->starts_at?->format('d/m/Y') ?? '—' }} → {{ $ad->ends_at?->format('d/m/Y') ?? '—' }}
                            @else
                                Daima
                            @endif
                        </td>
                        <td class="px-5 py-3.5">
                            <div class="flex flex-wrap justify-end gap-1.5">
                                <a href="{{ route('admin.advertisements.edit', $ad) }}"
                                   class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2.5 py-1.5 font-semibold transition-colors whitespace-nowrap">
                                    <i class="fas fa-pen text-[9px]"></i>
                                    <span>Hariri</span>
                                </a>
                                <form method="POST" action="{{ route('admin.advertisements.destroy', $ad) }}" onsubmit="return confirm('Futa tangazo hili?');">
                                    @csrf @method('DELETE')
                                    <button class="inline-flex items-center gap-1.5 text-[11px] bg-red-50 text-red-800 border border-red-200 hover:bg-red-100 rounded-md px-2.5 py-1.5 font-semibold transition-colors whitespace-nowrap">
                                        <i class="fas fa-trash text-[9px]"></i>
                                        <span>Futa</span>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center">
                            <div class="flex flex-col items-center gap-2">
                                <svg class="w-9 h-9 text-emerald-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z"/>
                                </svg>
                                <span class="text-sm text-gray-600 font-medium">Hakuna matangazo bado.</span>
                                <a href="{{ route('admin.advertisements.create') }}"
                                   class="inline-flex items-center gap-1.5 text-xs bg-emerald-800 hover:bg-emerald-900 text-white rounded-lg px-3 py-1.5 font-semibold mt-1 transition-colors">
                                    <i class="fas fa-plus text-[9px]"></i>
                                    <span>Chapisha Tangazo la Kwanza</span>
                                </a>
                            </div>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Mobile cards --}}
        <div class="md:hidden divide-y divide-gray-100">
            @forelse($advertisements as $ad)
            <div class="p-3.5">
                <div class="flex items-start gap-3 mb-2.5">
                    <img src="{{ $ad->image_url }}" alt="" class="w-16 h-16 object-cover rounded-lg border border-gray-200 flex-shrink-0">
                    <div class="min-w-0 flex-1">
                        @if($ad->title)
                            <div class="text-sm font-semibold text-gray-900 truncate">{{ $ad->title }}</div>
                        @endif
                        <div class="text-xs text-gray-600 line-clamp-2">{{ \Illuminate\Support\Str::limit($ad->caption, 100) }}</div>
                        <div class="text-[10px] text-gray-400 mt-1">{{ $ad->created_at?->format('d/m/Y H:i') }}</div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-1.5 mb-2.5">
                    @if($ad->show_popup)
                        <span class="inline-flex items-center gap-1 text-[10px] bg-amber-50 text-amber-800 border border-amber-200 rounded-full px-2 py-0.5 font-semibold">
                            <i class="fas fa-window-maximize text-[8px]"></i> Popup
                        </span>
                    @endif
                    @if($ad->is_active && $ad->isLive())
                        <span class="inline-flex items-center gap-1 text-[10px] bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-full px-2 py-0.5 font-semibold">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Inaonekana
                        </span>
                    @elseif($ad->is_active)
                        <span class="inline-flex items-center gap-1 text-[10px] bg-blue-50 text-blue-800 border border-blue-200 rounded-full px-2 py-0.5 font-semibold">
                            <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span> Imeratibiwa
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 text-[10px] bg-gray-100 text-gray-600 border border-gray-200 rounded-full px-2 py-0.5 font-semibold">
                            <span class="w-1.5 h-1.5 rounded-full bg-gray-400"></span> Zimefichwa
                        </span>
                    @endif
                </div>

                <div class="text-[10px] text-gray-500 mb-2.5">
                    <i class="fas fa-calendar-alt mr-1"></i>
                    @if($ad->starts_at || $ad->ends_at)
                        {{ $ad->starts_at?->format('d/m/Y') ?? '—' }} → {{ $ad->ends_at?->format('d/m/Y') ?? '—' }}
                    @else
                        Daima
                    @endif
                </div>

                <div class="flex flex-wrap gap-1.5">
                    <a href="{{ route('admin.advertisements.edit', $ad) }}"
                       class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2.5 py-1.5 font-semibold transition-colors">
                        <i class="fas fa-pen text-[9px]"></i>
                        <span>Hariri</span>
                    </a>
                    <form method="POST" action="{{ route('admin.advertisements.destroy', $ad) }}" onsubmit="return confirm('Futa tangazo hili?');">
                        @csrf @method('DELETE')
                        <button class="inline-flex items-center gap-1.5 text-[11px] bg-red-50 text-red-800 border border-red-200 hover:bg-red-100 rounded-md px-2.5 py-1.5 font-semibold transition-colors">
                            <i class="fas fa-trash text-[9px]"></i>
                            <span>Futa</span>
                        </button>
                    </form>
                </div>
            </div>
            @empty
            <div class="p-8 text-center">
                <svg class="w-9 h-9 text-emerald-200 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z"/>
                </svg>
                <span class="text-sm text-gray-600 font-medium block mb-2">Hakuna matangazo bado.</span>
                <a href="{{ route('admin.advertisements.create') }}"
                   class="inline-flex items-center gap-1.5 text-xs bg-emerald-800 hover:bg-emerald-900 text-white rounded-lg px-3 py-1.5 font-semibold transition-colors">
                    <i class="fas fa-plus text-[9px]"></i>
                    <span>Chapisha Tangazo la Kwanza</span>
                </a>
            </div>
            @endforelse
        </div>
    </div>

    {{-- Pagination --}}
    @if($advertisements->hasPages())
    <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
        {{ $advertisements->links() }}
    </div>
    @endif
</div>
@endsection