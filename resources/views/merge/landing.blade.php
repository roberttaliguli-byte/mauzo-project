@extends('layouts.guest')

@section('title', 'Unganisha Biashara | MauzoSheetAI')

@section('content')
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<div class="w-full max-w-md bg-white text-gray-900 rounded-2xl shadow-2xl p-6 sm:p-8" style="position:relative;z-index:1;">
    <div class="text-center mb-5">
        <div class="text-3xl mb-2"><i class="fa-solid fa-code-branch text-emerald-700"></i></div>
        <h1 class="text-xl font-bold">Unganisha Biashara Zilizopo</h1>
        <p class="text-sm text-gray-500 mt-1">MauzoSheet AI</p>
    </div>

    @if(session('error'))
        <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-3 text-sm mb-4">{{ session('error') }}</div>
    @endif

    @if($error || !$mergeRequest)
        <div class="bg-amber-50 border border-amber-200 text-amber-900 rounded-lg px-4 py-3 text-sm">
            {{ $error ?: 'Ombi hili halipatikani.' }}
        </div>
        <div class="text-center mt-5">
            <a href="{{ route('login') }}" class="inline-block bg-emerald-700 hover:bg-emerald-800 text-white px-5 py-2 rounded-lg text-sm font-medium">Ingia MauzoSheet</a>
        </div>
    @else
        <div class="bg-gray-50 border border-gray-200 rounded-lg p-4 text-sm space-y-2 mb-4">
            <p><span class="text-gray-500">Kampuni kuu:</span> <strong>{{ $mergeRequest->mainCompany?->company_name }}</strong></p>
            <p><span class="text-gray-500">Biashara yenu:</span> <strong>{{ $mergeRequest->secondaryCompany?->company_name }}</strong></p>
            <p><span class="text-gray-500">Matawi ya biashara yenu:</span> <strong>{{ count($mergeRequest->snapshot['branches'] ?? []) }}</strong></p>
            <p><span class="text-gray-500">Kiungo kinaisha:</span> <strong>{{ $mergeRequest->token_expires_at?->format('d/m/Y H:i') }}</strong></p>
        </div>

        <div class="text-sm text-gray-700 space-y-2 mb-5">
            <p>Ukikubali kuunganisha:</p>
            <ul class="list-disc list-inside space-y-1 text-gray-600">
                <li>Biashara yenu itakuwa tawi chini ya kampuni kuu iliyopo juu.</li>
                <li>Data yote (bidhaa, mauzo, madeni, wateja, wafanyakazi) itahifadhiwa kama ilivyo.</li>
                <li>Mtaendelea kuingia kwa akaunti yenu na kuona tawi lenu tu.</li>
                <li>Hakuna kitakachobadilika bila idhini yako hapa.</li>
            </ul>
            <p class="text-xs text-gray-400">Hakikisha umeingia na akaunti ya boss wa biashara iliyolengwa kabla ya kukubali.</p>
        </div>

        <div class="flex gap-3">
            <form method="POST" action="{{ route('merge.approve.token', $token) }}" class="flex-1">
                @csrf
                <button type="submit" class="w-full bg-emerald-700 hover:bg-emerald-800 text-white px-4 py-2.5 rounded-lg text-sm font-medium">
                    <i class="fa-solid fa-circle-check mr-1"></i> Nakubali
                </button>
            </form>
            <form method="POST" action="{{ route('merge.reject.token', $token) }}" class="flex-1" onsubmit="return confirm('Kataa ombi hili la kuunganisha?');">
                @csrf
                <button type="submit" class="w-full bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 px-4 py-2.5 rounded-lg text-sm font-medium">
                    <i class="fa-solid fa-circle-xmark mr-1"></i> Kataa
                </button>
            </form>
        </div>

        <div class="text-center mt-4">
            <a href="{{ route('login') }}" class="text-sm text-emerald-700 hover:underline">Hujaingia? Ingia hapa kwanza</a>
        </div>
    @endif
</div>
@endsection
