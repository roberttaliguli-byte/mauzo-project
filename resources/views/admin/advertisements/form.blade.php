@extends('layouts.admin')

@section('title', $advertisement->exists ? 'Hariri Tangazo' : 'Tangazo Jipya')
@section('page-title', $advertisement->exists ? 'Hariri Tangazo' : 'Chapisha Tangazo Jipya')
@section('page-subtitle', 'Jaza taarifa za tangazo — picha, caption na ratiba ya kuonekana.')

@section('content')
<div class="max-w-3xl mx-auto space-y-4 md:space-y-5">

    {{-- ============================================================
         FLASH / ERRORS
    ============================================================ --}}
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
                            <i class="fas {{ $advertisement->exists ? 'fa-pen' : 'fa-bullhorn' }} text-sm"></i>
                        </span>
                        <div class="min-w-0">
                            <h2 class="text-base sm:text-lg md:text-xl font-bold text-white truncate">
                                {{ $advertisement->exists ? 'Hariri Tangazo' : 'Tangazo Jipya' }}
                            </h2>
                            <p class="text-[11px] md:text-xs text-emerald-100/90 mt-0.5 leading-snug">
                                {{ $advertisement->exists ? 'Sasisha taarifa za tangazo lililopo.' : 'Unda tangazo jipya la kuonyesha kwa wateja.' }}
                            </p>
                        </div>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:flex-shrink-0">
                    <a href="{{ route('admin.advertisements.index') }}"
                       class="inline-flex items-center gap-2 bg-white/15 hover:bg-white/25 border border-white/20 text-white px-3.5 py-2 rounded-lg text-xs font-semibold transition-colors">
                        <i class="fas fa-arrow-left text-[11px]"></i>
                        <span>Rudi kwenye Matangazo</span>
                    </a>
                </div>
            </div>

            {{-- Status summary strip --}}
            <div class="mt-3.5 md:mt-4 grid grid-cols-1 sm:grid-cols-3 gap-2 md:gap-2.5">
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas {{ $advertisement->exists ? 'fa-pen' : 'fa-plus' }} text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Hali</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">
                            {{ $advertisement->exists ? 'Inahaririwa' : 'Mpya' }}
                        </div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-eye text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Uonekano</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">
                            {{ old('is_active', $advertisement->is_active) ? 'Imewezeshwa' : 'Imezimwa' }}
                        </div>
                    </div>
                </div>
                <div class="flex items-center gap-2.5 bg-white/10 border border-white/15 rounded-lg px-3 py-2">
                    <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-emerald-400/25 text-white flex-shrink-0">
                        <i class="fas fa-window-maximize text-[11px]"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[9px] font-semibold uppercase tracking-wider text-emerald-200/80">Popup</div>
                        <div class="text-sm font-bold text-white truncate leading-tight">
                            {{ old('show_popup', $advertisement->show_popup) ? 'Ndiyo' : 'Hapana' }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- ============================================================
         B. FORM
    ============================================================ --}}
    <form method="POST" enctype="multipart/form-data"
          action="{{ $advertisement->exists ? route('admin.advertisements.update', $advertisement) : route('admin.advertisements.store') }}"
          class="space-y-4 md:space-y-5">
        @csrf
        @if($advertisement->exists) @method('PUT') @endif

        {{-- Content card --}}
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
                <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-edit text-xs"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-gray-900 text-sm">Maudhui ya Tangazo</h3>
                    <p class="text-[11px] text-gray-500">Kichwa, caption na picha</p>
                </div>
            </div>
            <div class="p-4 md:p-5 space-y-3.5">
                <div>
                    <label for="title" class="block text-[11px] font-semibold text-gray-700 mb-1">
                        Kichwa <span class="text-gray-400 font-normal">(hiari)</span>
                    </label>
                    <input type="text" id="title" name="title" value="{{ old('title', $advertisement->title) }}" maxlength="255"
                           placeholder="mf. Habari Mpya! / Tunakutakia heri ya mwaka mpya"
                           class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                </div>

                <div>
                    <label for="caption" class="block text-[11px] font-semibold text-gray-700 mb-1">
                        Caption / Maelezo <span class="text-red-600">*</span>
                    </label>
                    <textarea id="caption" name="caption" rows="5" required maxlength="5000"
                              placeholder="Andika habari, tangazo la kipengele kipya, au salamu za heri..."
                              class="w-full rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">{{ old('caption', $advertisement->caption) }}</textarea>
                    <p class="text-[10px] text-gray-400 mt-1">Upeo: herufi 5,000.</p>
                </div>

                <div>
                    <label for="image" class="block text-[11px] font-semibold text-gray-700 mb-1">
                        Picha ya Tangazo <span class="text-red-600">{{ $advertisement->exists ? '' : '*' }}</span>
                    </label>

                    @if($advertisement->exists && $advertisement->image_url)
                        <div class="flex items-start gap-3 mb-2.5">
                            <img src="{{ $advertisement->image_url }}" alt=""
                                 class="w-24 h-24 object-cover rounded-lg border border-gray-200 flex-shrink-0">
                            <div class="text-[11px] text-gray-500 leading-relaxed">
                                <div class="font-semibold text-gray-700 mb-0.5">Picha ya sasa</div>
                                <div>Pakia picha mpya ili kuibadilisha. Ukiacha tupu, picha hii itabaki.</div>
                            </div>
                        </div>
                    @endif

                    <input type="file" id="image" name="image" accept="image/*" {{ $advertisement->exists ? '' : 'required' }}
                           class="w-full text-sm text-gray-700 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-800 hover:file:bg-emerald-100 file:cursor-pointer rounded-lg border border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200">
                    <p class="text-[10px] text-gray-400 mt-1">Kiwango cha chini 1080×1080px · kiwango cha juu 5MB · JPG/PNG/WEBP.</p>
                </div>

                <div>
                    <label for="link_url" class="block text-[11px] font-semibold text-gray-700 mb-1">
                        Kiungo <span class="text-gray-400 font-normal">(hiari — kubofya picha hufungua)</span>
                    </label>
                    <input type="url" id="link_url" name="link_url" value="{{ old('link_url', $advertisement->link_url) }}" maxlength="500"
                           placeholder="https://..."
                           class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                </div>
            </div>
        </div>

        {{-- Schedule card --}}
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
                <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-calendar-alt text-xs"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-gray-900 text-sm">Ratiba ya Kuonekana</h3>
                    <p class="text-[11px] text-gray-500">Acha tupu kuonyesha daima</p>
                </div>
            </div>
            <div class="p-4 md:p-5">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label for="starts_at" class="block text-[11px] font-semibold text-gray-700 mb-1">Kuanzia</label>
                        <input type="datetime-local" id="starts_at" name="starts_at"
                               value="{{ old('starts_at', $advertisement->starts_at?->format('Y-m-d\TH:i')) }}"
                               class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                    </div>
                    <div>
                        <label for="ends_at" class="block text-[11px] font-semibold text-gray-700 mb-1">Mpaka</label>
                        <input type="datetime-local" id="ends_at" name="ends_at"
                               value="{{ old('ends_at', $advertisement->ends_at?->format('Y-m-d\TH:i')) }}"
                               class="w-full h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                    </div>
                </div>
            </div>
        </div>

        {{-- Display options card --}}
        <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
            <div class="px-4 md:px-5 py-3 border-b border-gray-100 flex items-center gap-3">
                <div class="w-8 h-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-sliders-h text-xs"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-gray-900 text-sm">Mipangilio ya Uonekano</h3>
                    <p class="text-[11px] text-gray-500">Washa/zima na mpangilio</p>
                </div>
            </div>
            <div class="p-4 md:p-5 space-y-3">
                <label class="flex items-start gap-3 p-3 rounded-lg border border-gray-200 hover:border-emerald-300 hover:bg-emerald-50/30 transition-colors cursor-pointer">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $advertisement->is_active))
                           class="w-4 h-4 mt-0.5 text-emerald-600 border-gray-300 rounded focus:ring-emerald-500 flex-shrink-0">
                    <div class="min-w-0">
                        <div class="text-xs font-semibold text-gray-900">Imewezeshwa</div>
                        <div class="text-[11px] text-gray-500 mt-0.5">Wateja wanaweza kuona tangazo hili.</div>
                    </div>
                </label>

                <label class="flex items-start gap-3 p-3 rounded-lg border border-gray-200 hover:border-emerald-300 hover:bg-emerald-50/30 transition-colors cursor-pointer">
                    <input type="checkbox" name="show_popup" value="1" @checked(old('show_popup', $advertisement->show_popup))
                           class="w-4 h-4 mt-0.5 text-emerald-600 border-gray-300 rounded focus:ring-emerald-500 flex-shrink-0">
                    <div class="min-w-0">
                        <div class="text-xs font-semibold text-gray-900">Onyesha kama Popup</div>
                        <div class="text-[11px] text-gray-500 mt-0.5">Huonekana mteja anapoingia — hujifunga baada ya sekunde 20.</div>
                    </div>
                </label>

                <div>
                    <label for="sort_order" class="block text-[11px] font-semibold text-gray-700 mb-1">
                        Mpangilio <span class="text-gray-400 font-normal">(nambari kubwa huonekana kwanza)</span>
                    </label>
                    <input type="number" id="sort_order" name="sort_order" min="0"
                           value="{{ old('sort_order', $advertisement->sort_order ?? 0) }}"
                           class="w-full sm:w-40 h-10 rounded-lg border-gray-300 bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-200 text-sm text-gray-900">
                </div>
            </div>
        </div>

        {{-- Actions --}}
        <div class="bg-white rounded-xl border border-gray-200 p-4 md:p-5">
            <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <a href="{{ route('admin.advertisements.index') }}"
                   class="inline-flex items-center justify-center gap-2 h-10 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 px-5 rounded-lg text-sm font-semibold transition-colors">
                    <i class="fas fa-times text-xs"></i>
                    <span>Ghairi</span>
                </a>
                <button type="submit"
                        class="inline-flex items-center justify-center gap-2 h-10 bg-emerald-800 hover:bg-emerald-900 text-white px-5 rounded-lg text-sm font-semibold transition-colors">
                    <i class="fas fa-save text-xs"></i>
                    <span>{{ $advertisement->exists ? 'Hifadhi Mabadiliko' : 'Chapisha Tangazo' }}</span>
                </button>
            </div>
        </div>
    </form>
</div>
@endsection