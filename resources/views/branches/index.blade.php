@extends('layouts.app')

@section('title', 'Matawi | MAUZO SHEET')

@section('page-title')
    <h1 class="text-xl md:text-2xl font-bold text-gray-900 pl-3">Matawi ya Biashara</h1>
@endsection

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
    @if(session('error'))
        <div class="flex items-start gap-3 bg-red-50 border border-red-200 text-red-900 rounded-lg px-4 py-3 text-sm">
            <svg class="w-4 h-4 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <span>{{ session('error') }}</span>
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
         A. HEADER BAND — clear, readable, responsive
    ============================================================ --}}
    <div class="relative rounded-xl overflow-hidden bg-gradient-to-r from-emerald-800 via-emerald-700 to-emerald-600">
        {{-- subtle dot texture --}}
        <div class="absolute inset-0 opacity-[0.08]" style="background-image: radial-gradient(circle at 1px 1px, white 1px, transparent 0); background-size: 18px 18px;"></div>
        <div class="absolute -top-10 -right-10 w-36 h-36 rounded-full bg-emerald-300/20 blur-3xl pointer-events-none"></div>

        <div class="relative px-4 sm:px-5 md:px-6 py-4 md:py-5">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3 sm:gap-4">
                {{-- Title block --}}
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex items-center justify-center w-9 h-9 rounded-lg bg-white/15 text-white flex-shrink-0">
                            <i class="fas fa-code-branch text-sm"></i>
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-base sm:text-lg md:text-xl font-bold text-white truncate">Matawi ya Biashara</h2>
                            <p class="text-[11px] md:text-xs text-emerald-100/90 mt-0.5 leading-snug">
                                Simamia matawi, badilisha tawi linalotumika, na unganisha biashara.
                            </p>
                        </div>
                    </div>
                </div>

                {{-- Actions — always show text + icon --}}
                <div class="flex flex-wrap items-center gap-2 sm:flex-shrink-0">
                    @if($canViewAllBranches ?? $isBoss)
                        <a href="{{ route('matawi-yote') }}"
                           class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                            <i class="fas fa-layer-group text-[11px]"></i>
                            <span>Matawi Yote</span>
                        </a>
                    @endif
                    @if($isBoss)
                        <a href="#unda-tawi"
                           class="inline-flex items-center gap-2 bg-white hover:bg-emerald-50 text-emerald-800 px-3.5 py-2 rounded-lg text-xs font-bold shadow-sm transition-colors">
                            <i class="fas fa-plus text-[11px]"></i>
                            <span>Unda Tawi Jipya</span>
                        </a>
                    @endif
                </div>
            </div>

            {{-- KPI strip — clearly readable cards --}}
            <div class="mt-3.5 md:mt-4 grid grid-cols-1 sm:grid-cols-3 gap-2 md:gap-2.5">
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-code-branch text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Jumla</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ $branches->count() }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-check-circle text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Hai</div>
                        <div class="text-sm font-bold text-white tabular-nums leading-tight">{{ $branches->where('is_active', true)->count() }}</div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-map-marker-alt text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Sasa</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">{{ $activeBranch?->name ?? '—' }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ============================================================
         B. ACTIVE BRANCH SELECTION
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                <i class="fas fa-exchange-alt text-xs"></i>
            </div>
            <div class="min-w-0">
                <h3 class="font-semibold text-gray-900 text-sm">Tawi Linalotumika</h3>
                <p class="text-[11px] text-gray-500">Shughuli zote hutumia tawi hili</p>
            </div>
        </div>
        <div class="p-4 md:p-5">
            <div class="bg-emerald-50/70 border border-emerald-200 rounded-lg px-3.5 py-2.5 mb-3.5 flex items-start gap-2.5">
                <svg class="w-4 h-4 mt-0.5 flex-shrink-0 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <p class="text-xs md:text-sm text-emerald-900 leading-relaxed">
                    @if($activeBranch)
                        Unafanya kazi kwenye <span class="font-bold">{{ $activeBranch->name }}</span>@if($activeBranch->is_default) <span class="text-emerald-700">(Msingi)</span>@endif.
                    @else
                        Hakuna tawi lililochaguliwa.
                    @endif
                    Bidhaa, mauzo, na ripoti huwa za tawi hili tu.
                </p>
            </div>

            <form method="POST" action="{{ route('branches.switch') }}" class="flex flex-col sm:flex-row gap-2.5 sm:items-end">
                @csrf
                <div class="flex-1 min-w-0">
                    <label for="branch_id" class="block text-[11px] font-semibold text-gray-700 mb-1">Chagua Tawi</label>
                    <select id="branch_id" name="branch_id"
                            class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" @selected($activeBranch && (int) $activeBranch->id === (int) $branch->id) @disabled(!$branch->is_active)>
                                {{ $branch->name }} @if($branch->is_default) (Msingi) @endif @unless($branch->is_active) (Limezimwa) @endunless
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="submit"
                        class="h-10 inline-flex items-center justify-center gap-2 bg-emerald-800 hover:bg-emerald-900 text-white px-5 rounded-lg text-sm font-semibold transition-colors">
                    <i class="fas fa-sync-alt text-xs"></i>
                    <span>Badilisha Tawi</span>
                </button>
            </form>
        </div>
    </div>

    {{-- ============================================================
         TAWI ZILIZOFUTWA (can be retrieved)
    ============================================================ --}}
    @if(isset($trashedBranches) && $trashedBranches->count())
    <div class="bg-white rounded-xl border border-gray-200 p-4">
        <h3 class="font-semibold text-gray-900 text-sm mb-1"><i class="fas fa-trash-restore text-emerald-700 mr-1"></i>Tawi Zilizofutwa</h3>
        <p class="text-xs text-gray-500 mb-3">Matawi haya yalifutwa na yanaweza kurejeshwa. Tawi kuu (msingi) haliwezi kufutwa wala kuzimwa.</p>
        <div class="space-y-2">
            @foreach($trashedBranches as $trashed)
            <div class="flex flex-wrap items-center gap-3 border border-gray-200 rounded-lg px-4 py-3">
                <div class="flex-1 min-w-[180px]">
                    <div class="text-sm font-medium text-gray-900">{{ $trashed->name }}</div>
                    <div class="text-xs text-gray-400">
                        @if($trashed->code) {{ $trashed->code }} · @endif
                        Limefutwa {{ $trashed->deleted_at?->format('d/m/Y H:i') }}
                    </div>
                </div>
                <form method="POST" action="{{ route('branches.restore', $trashed) }}">
                    @csrf
                    <button class="text-xs bg-emerald-700 hover:bg-emerald-800 text-white rounded px-3 py-1.5 font-medium">
                        <i class="fas fa-trash-restore mr-1"></i>Rejesha Tawi
                    </button>
                </form>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    {{-- ============================================================
         C. BRANCH LIST / ORODHA YA MATAWI
    ============================================================ --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-list text-xs"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-gray-900 text-sm">Orodha ya Matawi</h3>
                    <p class="text-[11px] text-gray-500 truncate">Matawi yote yaliyosajiliwa</p>
                </div>
            </div>
            <span class="inline-flex items-center text-[11px] font-semibold bg-emerald-50 text-emerald-800 rounded-full px-2.5 py-1 flex-shrink-0">
                {{ $branches->count() }}
            </span>
        </div>

        {{-- Desktop table --}}
        <div class="hidden md:block overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600 text-left border-b border-gray-200">
                    <tr>
                        <th class="px-5 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Jina la Tawi</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Mahali</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Simu</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider text-center">Bidhaa</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider text-center">Wafanyakazi</th>
                        <th class="px-4 py-2.5 font-semibold text-[10px] uppercase tracking-wider">Hali</th>
                        <th class="px-5 py-2.5 font-semibold text-[10px] uppercase tracking-wider text-right">Vitendo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($branches as $branch)
                    <tr class="hover:bg-emerald-50/30 transition-colors align-middle">
                        <td class="px-5 py-3.5">
                            <div class="font-semibold text-gray-900 flex flex-wrap items-center gap-1.5">
                                {{ $branch->name }}
                                @if($branch->is_default)
                                    <span class="text-[9px] bg-emerald-800 text-white rounded-full px-1.5 py-0.5 font-semibold uppercase tracking-wide">Msingi</span>
                                @endif
                                @if($activeBranch && (int) $activeBranch->id === (int) $branch->id)
                                    <span class="text-[9px] bg-blue-100 text-blue-800 rounded-full px-1.5 py-0.5 font-semibold uppercase tracking-wide">Sasa</span>
                                @endif
                            </div>
                            @if($branch->code)
                                <div class="text-[11px] text-gray-500 mt-0.5 font-mono">{{ $branch->code }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-3.5 text-gray-700 text-xs">{{ $branch->location ?: ($branch->region ?: '—') }}</td>
                        <td class="px-4 py-3.5 text-gray-700 text-xs">{{ $branch->phone ?: '—' }}</td>
                        <td class="px-4 py-3.5 text-center tabular-nums text-gray-900 font-medium text-xs">{{ $counts[$branch->id]['products'] ?? 0 }}</td>
                        <td class="px-4 py-3.5 text-center tabular-nums text-gray-900 font-medium text-xs">{{ $counts[$branch->id]['employees'] ?? 0 }}</td>
                        <td class="px-4 py-3.5">
                            @if($branch->is_active)
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-full px-2 py-0.5 font-semibold">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Hai
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 text-[11px] bg-red-50 text-red-800 border border-red-200 rounded-full px-2 py-0.5 font-semibold">
                                    <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span> Imezimwa
                                </span>
                            @endif
                        </td>
                        <td class="px-5 py-3.5">
                            <div class="flex flex-wrap justify-end gap-1.5">
                                @if($branch->is_active && (!$activeBranch || (int) $activeBranch->id !== (int) $branch->id))
                                    <form method="POST" action="{{ route('branches.switch') }}">
                                        @csrf
                                        <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                                        <button class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2.5 py-1.5 font-semibold transition-colors whitespace-nowrap">
                                            <i class="fas fa-check text-[9px]"></i>
                                            <span>Tumia</span>
                                        </button>
                                    </form>
                                @endif

                                <details class="inline-block relative">
                                    <summary class="list-none cursor-pointer inline-flex items-center gap-1.5 text-[11px] bg-white border border-gray-300 hover:border-emerald-600 hover:text-emerald-700 text-gray-700 rounded-md px-2.5 py-1.5 font-semibold transition-colors whitespace-nowrap">
                                        <i class="fas fa-pen text-[9px]"></i> <span>Hariri</span>
                                    </summary>
                                    <div class="absolute z-20 mt-1.5 right-0 w-72 bg-white rounded-xl border border-gray-200 shadow-xl p-4">
                                        <form method="POST" action="{{ route('branches.update', $branch) }}" class="space-y-2.5">
                                            @csrf @method('PUT')
                                            <div>
                                                <label class="block text-[11px] font-semibold text-gray-700 mb-1">Jina la Tawi</label>
                                                <input type="text" name="name" value="{{ $branch->name }}" required
                                                       class="w-full h-9 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                                            </div>
                                            <div>
                                                <label class="block text-[11px] font-semibold text-gray-700 mb-1">Mahali</label>
                                                <input type="text" name="location" value="{{ $branch->location }}" placeholder="Mahali"
                                                       class="w-full h-9 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                                            </div>
                                            <button class="w-full bg-emerald-800 hover:bg-emerald-900 text-white rounded-lg px-3 py-2 text-sm font-semibold transition-colors">
                                                Hifadhi
                                            </button>
                                        </form>
                                    </div>
                                </details>

                                @if($isBoss)
                                    <form method="POST" action="{{ route($branch->is_active ? 'branches.deactivate' : 'branches.activate', $branch) }}">
                                        @csrf
                                        <button class="inline-flex items-center gap-1.5 text-[11px] rounded-md px-2.5 py-1.5 font-semibold border transition-colors whitespace-nowrap
                                            {{ $branch->is_active ? 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100' : 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100' }}">
                                            <i class="fas {{ $branch->is_active ? 'fa-power-off' : 'fa-toggle-on' }} text-[9px]"></i>
                                            <span>{{ $branch->is_active ? 'Zima' : 'Washa' }}</span>
                                        </button>
                                    </form>
                                    @unless($branch->is_default)
                                    <form method="POST" action="{{ route('branches.destroy', $branch) }}" onsubmit="return confirm('Futa tawi hili? Neno la siri linahitajika.');">
                                        @csrf @method('DELETE')
                                        <input type="password" name="password" required placeholder="Neno la siri" autocomplete="current-password"
                                               class="w-28 rounded-md border-gray-300 text-[11px] shadow-sm focus:border-red-400 focus:ring-red-400 px-2 py-1.5">
                                        <button class="inline-flex items-center gap-1.5 text-[11px] bg-red-50 text-red-800 border border-red-200 hover:bg-red-100 rounded-md px-2.5 py-1.5 font-semibold transition-colors whitespace-nowrap">
                                            <i class="fas fa-trash text-[9px]"></i>
                                            <span>Futa</span>
                                        </button>
                                    </form>
                                    @endunless
                                @endif
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="7" class="px-4 py-10 text-center">
                            <div class="flex flex-col items-center gap-2">
                                <svg class="w-9 h-9 text-emerald-200" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                                </svg>
                                <span class="text-sm text-gray-600 font-medium">Hakuna matawi yaliyopatikana.</span>
                            </div>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Mobile cards --}}
        <div class="md:hidden divide-y divide-gray-100">
            @forelse($branches as $branch)
            <div class="p-3.5">
                <div class="flex items-start justify-between gap-2 mb-2.5">
                    <div class="min-w-0">
                        <div class="font-semibold text-gray-900 text-sm flex flex-wrap items-center gap-1.5">
                            {{ $branch->name }}
                            @if($branch->is_default)
                                <span class="text-[9px] bg-emerald-800 text-white rounded-full px-1.5 py-0.5 font-semibold uppercase">Msingi</span>
                            @endif
                            @if($activeBranch && (int) $activeBranch->id === (int) $branch->id)
                                <span class="text-[9px] bg-blue-100 text-blue-800 rounded-full px-1.5 py-0.5 font-semibold uppercase">Sasa</span>
                            @endif
                        </div>
                        @if($branch->code)
                            <div class="text-[11px] text-gray-500 mt-0.5 font-mono">{{ $branch->code }}</div>
                        @endif
                    </div>
                    @if($branch->is_active)
                        <span class="inline-flex items-center gap-1 text-[10px] bg-emerald-50 text-emerald-800 border border-emerald-200 rounded-full px-2 py-0.5 font-semibold flex-shrink-0">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> Hai
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1 text-[10px] bg-red-50 text-red-800 border border-red-200 rounded-full px-2 py-0.5 font-semibold flex-shrink-0">
                            <span class="w-1.5 h-1.5 rounded-full bg-red-500"></span> Imezimwa
                        </span>
                    @endif
                </div>

                <dl class="grid grid-cols-2 gap-x-3 gap-y-1.5 text-xs mb-2.5">
                    <div>
                        <dt class="text-[10px] text-gray-500">Mahali</dt>
                        <dd class="text-gray-900 font-medium truncate">{{ $branch->location ?: ($branch->region ?: '—') }}</dd>
                    </div>
                    <div>
                        <dt class="text-[10px] text-gray-500">Simu</dt>
                        <dd class="text-gray-900 font-medium truncate">{{ $branch->phone ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-[10px] text-gray-500">Bidhaa</dt>
                        <dd class="text-gray-900 font-medium">{{ $counts[$branch->id]['products'] ?? 0 }}</dd>
                    </div>
                    <div>
                        <dt class="text-[10px] text-gray-500">Wafanyakazi</dt>
                        <dd class="text-gray-900 font-medium">{{ $counts[$branch->id]['employees'] ?? 0 }}</dd>
                    </div>
                </dl>

                <div class="flex flex-wrap gap-1.5">
                    @if($branch->is_active && (!$activeBranch || (int) $activeBranch->id !== (int) $branch->id))
                        <form method="POST" action="{{ route('branches.switch') }}">
                            @csrf
                            <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                            <button class="inline-flex items-center gap-1.5 text-[11px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2.5 py-1.5 font-semibold transition-colors">
                                <i class="fas fa-check text-[9px]"></i>
                                <span>Tumia</span>
                            </button>
                        </form>
                    @endif

                    <details class="inline-block">
                        <summary class="list-none cursor-pointer inline-flex items-center gap-1.5 text-[11px] bg-white border border-gray-300 hover:border-emerald-600 hover:text-emerald-700 text-gray-700 rounded-md px-2.5 py-1.5 font-semibold transition-colors">
                            <i class="fas fa-pen text-[9px]"></i> <span>Hariri</span>
                        </summary>
                        <div class="mt-1.5 bg-gray-50 rounded-lg border border-gray-200 p-2.5">
                            <form method="POST" action="{{ route('branches.update', $branch) }}" class="space-y-2">
                                @csrf @method('PUT')
                                <input type="text" name="name" value="{{ $branch->name }}" required placeholder="Jina la tawi"
                                       class="w-full h-9 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                                <input type="text" name="location" value="{{ $branch->location }}" placeholder="Mahali"
                                       class="w-full h-9 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                                <button class="w-full bg-emerald-800 hover:bg-emerald-900 text-white rounded-lg px-3 py-1.5 text-xs font-semibold">Hifadhi</button>
                            </form>
                        </div>
                    </details>

                    @if($isBoss)
                        <form method="POST" action="{{ route($branch->is_active ? 'branches.deactivate' : 'branches.activate', $branch) }}">
                            @csrf
                            <button class="inline-flex items-center gap-1.5 text-[11px] rounded-md px-2.5 py-1.5 font-semibold border transition-colors
                                {{ $branch->is_active ? 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100' : 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100' }}">
                                <i class="fas {{ $branch->is_active ? 'fa-power-off' : 'fa-toggle-on' }} text-[9px]"></i>
                                <span>{{ $branch->is_active ? 'Zima' : 'Washa' }}</span>
                            </button>
                        </form>
                        @unless($branch->is_default)
                        <form method="POST" action="{{ route('branches.destroy', $branch) }}" onsubmit="return confirm('Futa tawi hili? Neno la siri linahitajika.');">
                            @csrf @method('DELETE')
                            <input type="password" name="password" required placeholder="Neno la siri" autocomplete="current-password"
                                   class="w-28 rounded-md border-gray-300 text-[11px] shadow-sm focus:border-red-400 focus:ring-red-400 px-2 py-1.5">
                            <button class="inline-flex items-center gap-1.5 text-[11px] bg-red-50 text-red-800 border border-red-200 hover:bg-red-100 rounded-md px-2.5 py-1.5 font-semibold transition-colors">
                                <i class="fas fa-trash text-[9px]"></i>
                                <span>Futa</span>
                            </button>
                        </form>
                        @endunless
                    @endif
                </div>
            </div>
            @empty
            <div class="p-8 text-center">
                <svg class="w-9 h-9 text-emerald-200 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                </svg>
                <span class="text-sm text-gray-600 font-medium">Hakuna matawi yaliyopatikana.</span>
            </div>
            @endforelse
        </div>
    </div>

    @if($isBoss)
    {{-- ============================================================
         D. CREATE NEW BRANCH
    ============================================================ --}}
    <div id="unda-tawi" class="bg-white rounded-xl border border-gray-200 overflow-hidden scroll-mt-24">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                <i class="fas fa-plus text-xs"></i>
            </div>
            <div>
                <h3 class="font-semibold text-gray-900 text-sm">Unda Tawi Jipya</h3>
                <p class="text-[11px] text-gray-500">Ongeza tawi jipya kwenye biashara yako</p>
            </div>
        </div>
        <form method="POST" action="{{ route('branches.store') }}" class="p-4 md:p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3.5">
            @csrf
            <div>
                <label for="new-name" class="block text-[11px] font-semibold text-gray-700 mb-1">Jina la Tawi <span class="text-red-600">*</span></label>
                <input id="new-name" type="text" name="name" required placeholder="mf. Tawi la Arusha"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div>
                <label for="new-code" class="block text-[11px] font-semibold text-gray-700 mb-1">Msimbo</label>
                <input id="new-code" type="text" name="code" placeholder="mf. MAIN-2"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div>
                <label for="new-location" class="block text-[11px] font-semibold text-gray-700 mb-1">Mahali</label>
                <input id="new-location" type="text" name="location" placeholder="mf. Kariakoo"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div>
                <label for="new-region" class="block text-[11px] font-semibold text-gray-700 mb-1">Mkoa</label>
                <input id="new-region" type="text" name="region" placeholder="mf. Dar es Salaam"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div>
                <label for="new-phone" class="block text-[11px] font-semibold text-gray-700 mb-1">Simu</label>
                <input id="new-phone" type="text" name="phone" placeholder="+255 7xx xxx xxx"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div>
                <label for="new-email" class="block text-[11px] font-semibold text-gray-700 mb-1">Barua Pepe</label>
                <input id="new-email" type="email" name="email" placeholder="tawi@kampuni.com"
                       class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
            </div>
            <div class="sm:col-span-2 lg:col-span-3 flex justify-end pt-0.5">
                <button type="submit"
                        class="inline-flex items-center gap-2 bg-emerald-800 hover:bg-emerald-900 text-white px-5 py-2 rounded-lg text-sm font-semibold transition-colors">
                    <i class="fas fa-check text-xs"></i>
                    <span>Unda Tawi</span>
                </button>
            </div>
        </form>
    </div>
    @endif

    {{-- ============================================================
         E. MERGE EXISTING BUSINESSES
    ============================================================ --}}
    @if($isBoss || (isset($mergeIncoming) && $mergeIncoming->count()))
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
            <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                <i class="fas fa-handshake text-xs"></i>
            </div>
            <div>
                <h3 class="font-semibold text-gray-900 text-sm">Unganisha Biashara Zilizopo</h3>
                <p class="text-[11px] text-gray-500">Unganisha akaunti za biashara kuwa matawi ya kampuni moja</p>
            </div>
        </div>

        <div class="p-4 md:p-5 space-y-4">
            <div class="bg-emerald-50/70 border border-emerald-200 rounded-lg px-3.5 py-2.5 text-xs text-emerald-900 flex items-start gap-2.5">
                <svg class="w-4 h-4 mt-0.5 flex-shrink-0 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span>Mmiliki wa akaunti nyingine lazima aidhinishe ombi kabla ya kuunganisha.</span>
            </div>

            {{-- 1. Send merge request --}}
            @if($isBoss)
            <div>
                <h4 class="text-[10px] font-semibold uppercase tracking-wider text-gray-600 mb-2.5 flex items-center gap-2">
                    <span class="w-1 h-3.5 rounded-full bg-emerald-600"></span>
                    Tuma Ombi
                </h4>
                <form method="POST" action="{{ route('branches.merge.store') }}" class="flex flex-col sm:flex-row gap-2.5 sm:items-end">
                    @csrf
                    <div class="flex-1 min-w-0">
                        <label for="merge-email" class="block text-[11px] font-semibold text-gray-700 mb-1">Barua Pepe ya Akaunti</label>
                        <input type="email" id="merge-email" name="email" required placeholder="arusha@kampuni.com"
                               class="w-full h-10 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                    </div>
                    <button type="submit"
                            class="h-10 inline-flex items-center justify-center gap-2 bg-emerald-800 hover:bg-emerald-900 text-white px-5 rounded-lg text-sm font-semibold transition-colors">
                        <i class="fas fa-paper-plane text-xs"></i>
                        <span>Tuma Ombi</span>
                    </button>
                </form>
            </div>
            @endif

            {{-- 2. Outgoing requests --}}
            @if(isset($mergeOutgoing) && $mergeOutgoing->count())
            <div>
                <h4 class="text-[10px] font-semibold uppercase tracking-wider text-gray-600 mb-2.5 flex items-center gap-2">
                    <span class="w-1 h-3.5 rounded-full bg-amber-500"></span>
                    Maombi Uliyotuma
                    <span class="text-[9px] bg-emerald-50 text-emerald-800 rounded-full px-1.5 py-0.5 font-bold">{{ $mergeOutgoing->count() }}</span>
                </h4>
                <div class="space-y-1.5">
                    @foreach($mergeOutgoing as $req)
                    <div class="flex flex-wrap items-center gap-2.5 border border-gray-200 rounded-lg px-3 py-2.5">
                        <div class="flex-1 min-w-[160px]">
                            <div class="text-xs font-semibold text-gray-900 truncate">{{ $req->secondaryCompany?->company_name ?? $req->secondary_email }}</div>
                            <div class="text-[10px] text-gray-500 mt-0.5">
                                {{ $req->secondary_email }} · {{ $req->created_at?->format('d/m/Y') }}
                            </div>
                        </div>
                        @php
                            $statusMap = [
                                'completed' => ['label' => 'Imekamilika', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-200'],
                                'pending'   => ['label' => 'Inasubiri',   'class' => 'bg-amber-50 text-amber-800 border-amber-200'],
                                'approved'  => ['label' => 'Imeidhinishwa','class' => 'bg-blue-50 text-blue-800 border-blue-200'],
                                'rejected'  => ['label' => 'Imekataliwa', 'class' => 'bg-red-50 text-red-800 border-red-200'],
                            ];
                            $st = $statusMap[$req->status] ?? ['label' => ucfirst($req->status), 'class' => 'bg-gray-100 text-gray-800 border-gray-200'];
                        @endphp
                        <span class="text-[10px] rounded-full px-2 py-0.5 font-semibold border {{ $st['class'] }}">{{ $st['label'] }}</span>
                        <div class="flex flex-wrap gap-1.5">
                            @if($req->status === 'pending' || $req->status === 'approved')
                                <form method="POST" action="{{ route('branches.merge.cancel', $req) }}">@csrf
                                    <button class="inline-flex items-center gap-1 text-[10px] bg-white border border-red-300 text-red-800 hover:bg-red-50 rounded-md px-2 py-1 font-semibold transition-colors">
                                        <i class="fas fa-times text-[8px]"></i> <span>Batilisha</span>
                                    </button>
                                </form>
                            @endif
                            @if($req->status === 'approved')
                                <form method="POST" action="{{ route('branches.merge.confirm', $req) }}" onsubmit="return confirm('Thibitisha kuunganisha?');">@csrf
                                    <button class="inline-flex items-center gap-1 text-[10px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2 py-1 font-semibold transition-colors">
                                        <i class="fas fa-check text-[8px]"></i> <span>Thibitisha</span>
                                    </button>
                                </form>
                            @endif
                        </div>
                    </div>
                    @endforeach
                </div>
            </div>
            @endif

            {{-- 3. Incoming requests --}}
            @if(isset($mergeIncoming) && $mergeIncoming->count())
            <div>
                <h4 class="text-[10px] font-semibold uppercase tracking-wider text-gray-600 mb-2.5 flex items-center gap-2">
                    <span class="w-1 h-3.5 rounded-full bg-emerald-500"></span>
                    Maombi Uliyopokea
                    <span class="text-[9px] bg-emerald-50 text-emerald-800 rounded-full px-1.5 py-0.5 font-bold">{{ $mergeIncoming->count() }}</span>
                </h4>
                <div class="space-y-1.5">
                    @foreach($mergeIncoming as $req)
                    <div class="flex flex-wrap items-center gap-2.5 border border-gray-200 rounded-lg px-3 py-2.5">
                        <div class="flex-1 min-w-[160px]">
                            <div class="text-xs font-semibold text-gray-900 truncate">{{ $req->mainCompany?->company_name }}</div>
                            <div class="text-[10px] text-gray-500 mt-0.5">
                                Inataka kuunganisha · {{ $req->created_at?->format('d/m/Y') }}
                            </div>
                        </div>
                        @php
                            $incomingStatusMap = [
                                'completed' => ['label' => 'Imekamilika', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-200'],
                                'pending'   => ['label' => 'Inasubiri',   'class' => 'bg-amber-50 text-amber-800 border-amber-200'],
                                'approved'  => ['label' => 'Imeidhinishwa','class' => 'bg-blue-50 text-blue-800 border-blue-200'],
                                'rejected'  => ['label' => 'Imekataliwa', 'class' => 'bg-red-50 text-red-800 border-red-200'],
                            ];
                            $ist = $incomingStatusMap[$req->status] ?? ['label' => ucfirst($req->status), 'class' => 'bg-gray-100 text-gray-800 border-gray-200'];
                        @endphp
                        <span class="text-[10px] rounded-full px-2 py-0.5 font-semibold border {{ $ist['class'] }}">{{ $ist['label'] }}</span>
                        @if($req->status === 'pending')
                            <div class="flex flex-wrap gap-1.5">
                                <form method="POST" action="{{ route('branches.merge.approve', $req) }}">@csrf
                                    <button class="inline-flex items-center gap-1 text-[10px] bg-emerald-800 hover:bg-emerald-900 text-white rounded-md px-2 py-1 font-semibold transition-colors">
                                        <i class="fas fa-check text-[8px]"></i> <span>Kubali</span>
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('branches.merge.reject', $req) }}" onsubmit="return confirm('Kataa ombi?');">@csrf
                                    <button class="inline-flex items-center gap-1 text-[10px] bg-white border border-red-300 text-red-800 hover:bg-red-50 rounded-md px-2 py-1 font-semibold transition-colors">
                                        <i class="fas fa-times text-[8px]"></i> <span>Kataa</span>
                                    </button>
                                </form>
                            </div>
                        @endif
                    </div>
                    @endforeach
                </div>
            </div>
            @endif
        </div>
    </div>
    @endif
</div>
@endsection