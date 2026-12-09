@extends('layouts.admin')

@section('title', 'Unganisha Biashara')
@section('page-title', 'Unganisha Biashara Zilizopo')
@section('page-subtitle', 'Maombi ya kuunganisha biashara zilizopo kuwa matawi ya kampuni moja')

@section('content')
<div class="min-h-screen bg-gray-50/30">
    <div class="mb-4 md:mb-6 px-4 md:px-0">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <h1 class="text-xl md:text-2xl font-bold text-gray-900"><i class="fas fa-code-branch text-emerald-600 mr-2"></i>Unganisha Biashara Zilizopo</h1>
                <p class="text-gray-600 text-sm mt-1">Idhinisha, kataa au thibitisha maombi ya kuunganisha biashara kuwa matawi. Admin anaweza kutenda badala ya mwenye biashara ya pili.</p>
            </div>
            <div class="flex gap-2">
                <div class="bg-white px-3 py-2 rounded-lg shadow-sm border">
                    <div class="text-xs text-gray-500">Inasubiri Idhini</div>
                    <div class="text-xl font-bold text-amber-600">{{ $pendingCount }}</div>
                </div>
                <div class="bg-white px-3 py-2 rounded-lg shadow-sm border">
                    <div class="text-xs text-gray-500">Imeidhinishwa</div>
                    <div class="text-xl font-bold text-blue-600">{{ $approvedCount }}</div>
                </div>
                <div class="bg-white px-3 py-2 rounded-lg shadow-sm border">
                    <div class="text-xs text-gray-500">Imekamilika</div>
                    <div class="text-xl font-bold text-emerald-600">{{ $completedCount }}</div>
                </div>
            </div>
        </div>
    </div>

    @if(session('success'))
        <div class="mx-4 md:mx-0 mb-4 bg-green-50 border border-green-200 text-green-800 rounded-lg px-4 py-3 text-sm">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mx-4 md:mx-0 mb-4 bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-3 text-sm">{{ session('error') }}</div>
    @endif

    <div class="px-4 md:px-0 mb-4">
        <form method="GET" action="{{ route('admin.merge-requests.index') }}" class="flex flex-wrap gap-2 items-end">
            <div>
                <label for="status" class="block text-xs font-medium text-gray-600 mb-1">Hali</label>
                <select id="status" name="status" class="rounded-lg border-gray-300 shadow-sm text-sm px-3 py-2">
                    <option value="">Yote</option>
                    @foreach(['pending' => 'Inasubiri Idhini', 'approved' => 'Imeidhinishwa', 'completed' => 'Imekamilika', 'rejected' => 'Imekataliwa', 'expired' => 'Imeisha Muda', 'cancelled' => 'Imetengwa', 'rolled_back' => 'Imerejeshwa'] as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="bg-emerald-700 hover:bg-emerald-800 text-white px-4 py-2 rounded-lg text-sm font-medium">Chuja</button>
        </form>
    </div>

    <div class="mx-4 md:mx-0 bg-white rounded-xl shadow-sm border border-gray-100 overflow-x-auto">
        <table class="w-full min-w-[820px]">
            <thead>
                <tr class="bg-gray-50/80 border-b border-gray-100 text-left">
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider">Ombi</th>
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider">Kampuni Kuu</th>
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider">Biashara ya Kuunganishwa</th>
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider">Hali</th>
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider">Tarehe</th>
                    <th class="px-4 py-3 text-xs font-semibold text-gray-700 uppercase tracking-wider text-center">Vitendo (Admin)</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($requests as $req)
                <tr class="hover:bg-gray-50/60">
                    <td class="px-4 py-3">
                        <div class="text-sm font-semibold text-gray-900">#{{ $req->id }}</div>
                        <div class="text-xs text-gray-400">{{ $req->secondary_email }}</div>
                        @if($req->approved_via)
                            <div class="text-xs text-gray-400">Kupitia: {{ $req->approved_via }}</div>
                        @endif
                    </td>
                    <td class="px-4 py-3">
                        <div class="text-sm font-medium text-gray-900">{{ $req->mainCompany?->company_name ?? ('Kampuni #' . $req->main_company_id) }}</div>
                        <div class="text-xs text-gray-500">{{ $req->requestedBy?->email }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <div class="text-sm font-medium text-gray-900">{{ $req->secondaryCompany?->company_name ?? ('Kampuni #' . $req->secondary_company_id) }}</div>
                        <div class="text-xs text-gray-500">{{ $req->secondaryBoss?->email }}</div>
                        @if($req->snapshot['branches'] ?? false)
                            <div class="text-xs text-gray-400">{{ count($req->snapshot['branches']) }} tawi zitakazohamishiwa</div>
                        @endif
                    </td>
                    <td class="px-4 py-3">
                        @php
                            $badge = match($req->status) {
                                'pending' => 'bg-amber-50 text-amber-700',
                                'approved' => 'bg-blue-50 text-blue-700',
                                'completed' => 'bg-green-50 text-green-700',
                                'rejected', 'cancelled', 'expired' => 'bg-red-50 text-red-700',
                                default => 'bg-gray-100 text-gray-600',
                            };
                        @endphp
                        <span class="inline-flex px-2.5 py-1 rounded-full text-xs font-medium {{ $badge }}">{{ $req->status }}</span>
                    </td>
                    <td class="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{{ $req->created_at?->format('d/m/Y H:i') }}</td>
                    <td class="px-4 py-3">
                        <div class="flex flex-wrap justify-center gap-2">
                            @if(in_array($req->status, ['pending', 'expired']))
                                <form method="POST" action="{{ route('admin.merge-requests.approve', $req) }}" onsubmit="return confirm('Idhinisha kuunganisha kwa niaba ya mwenye biashara ya pili?');">
                                    @csrf
                                    <button class="text-xs bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 rounded-lg font-medium">Idhinisha</button>
                                </form>
                                <form method="POST" action="{{ route('admin.merge-requests.reject', $req) }}" onsubmit="return confirm('Kataa ombi hili?');">
                                    @csrf
                                    <button class="text-xs bg-red-50 text-red-700 border border-red-200 px-3 py-1.5 rounded-lg font-medium">Kataa</button>
                                </form>
                            @endif
                            @if($req->status === 'approved')
                                <form method="POST" action="{{ route('admin.merge-requests.confirm', $req) }}" onsubmit="return confirm('Thibitisha kuunganisha sasa? Data yote itahifadhiwa.');">
                                    @csrf
                                    <button class="text-xs bg-emerald-700 hover:bg-emerald-800 text-white px-3 py-1.5 rounded-lg font-medium">Thibitisha Kuunganisha</button>
                                </form>
                            @endif
                            @if(in_array($req->status, ['pending', 'approved', 'expired']))
                                <form method="POST" action="{{ route('admin.merge-requests.cancel', $req) }}" onsubmit="return confirm('Batili ombi hili?');">
                                    @csrf
                                    <button class="text-xs bg-gray-100 text-gray-700 px-3 py-1.5 rounded-lg font-medium">Batili</button>
                                </form>
                            @endif
                        </div>
                    </td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-4 py-10 text-center text-sm text-gray-500">Hakuna maombi ya kuunganisha yaliyopatikana.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="px-4 md:px-0 mt-4">
        {{ $requests->links() }}
    </div>
</div>
@endsection
