@extends('layouts.app')

@section('title', 'Habari na Matangazo | MAUZO SHEET')

@section('page-title')
    <h1 class="text-xl md:text-2xl font-bold text-gray-900 pl-3">
        <i class="fas fa-bullhorn text-emerald-700 mr-2"></i>Habari na Matangazo
    </h1>
@endsection

@section('content')
<div class="max-w-7xl mx-auto space-y-4 md:space-y-5">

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
                            <h2 class="text-base sm:text-lg md:text-xl font-bold text-white truncate">Habari na Matangazo</h2>
                            <p class="text-[11px] md:text-xs text-emerald-100/90 mt-0.5 leading-snug">
                                Habari mpya, matangazo na taarifa muhimu kutoka kwetu.
                            </p>
                        </div>
                    </div>
                </div>
                @if(!$advertisements->isEmpty())
                    <div class="flex flex-wrap items-center gap-2 sm:flex-shrink-0">
                        <span class="inline-flex items-center gap-2 bg-white/15 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold">
                            <i class="fas fa-newspaper text-[11px]"></i>
                            <span>{{ $advertisements->total() }} {{ $advertisements->total() === 1 ? 'Tangazo' : 'Matangazo' }}</span>
                        </span>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- ============================================================
         B. EMPTY STATE
    ============================================================ --}}
    @if($advertisements->isEmpty())
        <div class="bg-white rounded-xl border border-gray-200 p-10 md:p-14 text-center">
            <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-emerald-50 text-emerald-300 mb-4">
                <i class="fas fa-bullhorn text-2xl"></i>
            </div>
            <h3 class="text-base font-semibold text-gray-900 mb-1">Hakuna habari au matangazo kwa sasa</h3>
            <p class="text-sm text-gray-500 max-w-md mx-auto">
                Tunaposhiriki habari mpya, matangazo au taarifa muhimu, zitakuonekana hapa. Tafadhali angalia tena baadaye.
            </p>
        </div>
    @else

        {{-- ============================================================
             C. ADVERTISEMENT GRID
        ============================================================ --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 md:gap-4">
            @foreach($advertisements as $ad)
            <article class="group bg-white rounded-xl border border-gray-200 overflow-hidden hover:shadow-lg hover:border-emerald-200 transition-all duration-200 flex flex-col">

                {{-- Image --}}
                <div class="relative overflow-hidden bg-gray-50">
                    @if($ad->link_url)
                        <a href="{{ $ad->link_url }}" target="_blank" rel="noopener" class="block">
                            <img src="{{ $ad->image_url }}" alt="{{ $ad->title ?? 'Tangazo' }}"
                                 class="w-full aspect-square object-cover group-hover:scale-[1.03] transition-transform duration-300">
                            <span class="absolute top-2.5 right-2.5 inline-flex items-center justify-center w-7 h-7 rounded-full bg-white/90 backdrop-blur-sm text-emerald-700 shadow-sm" title="Fungua kiungo">
                                <i class="fas fa-external-link-alt text-[10px]"></i>
                            </span>
                        </a>
                    @else
                        <img src="{{ $ad->image_url }}" alt="{{ $ad->title ?? 'Tangazo' }}"
                             class="w-full aspect-square object-cover group-hover:scale-[1.03] transition-transform duration-300">
                    @endif
                </div>

                {{-- Content --}}
                <div class="p-3.5 md:p-4 flex-1 flex flex-col">
                    @if($ad->title)
                        <h3 class="font-bold text-gray-900 text-sm md:text-base leading-snug mb-1.5 line-clamp-2">
                            {{ $ad->title }}
                        </h3>
                    @endif
                    <p class="text-xs md:text-sm text-gray-600 whitespace-pre-line leading-relaxed line-clamp-[8] flex-1">
                        {{ $ad->caption }}
                    </p>

                    <div class="flex items-center gap-1.5 text-[10px] md:text-[11px] text-gray-400 mt-3 pt-2.5 border-t border-gray-100">
                        <i class="fas fa-calendar-alt text-[9px]"></i>
                        <span>{{ $ad->created_at?->format('d/m/Y') }}</span>
                    </div>
                </div>
            </article>
            @endforeach
        </div>

        {{-- ============================================================
             D. PAGINATION
        ============================================================ --}}
        @if($advertisements->hasPages())
            <div class="bg-white rounded-xl border border-gray-200 px-4 py-3">
                {{ $advertisements->links() }}
            </div>
        @endif
    @endif
</div>
@endsection