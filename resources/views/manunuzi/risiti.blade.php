@extends('layouts.app')

@section('title', 'Risiti ' . $risiti_number)

@section('content')
<div class="max-w-5xl mx-auto space-y-4 print:max-w-none print:m-0 print:p-0">

    <!-- Action Buttons (Hidden on Print) -->
    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-3 print:hidden mb-4">
        <a href="{{ route('manunuzi.index') }}" class="inline-flex justify-center items-center bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded hover:bg-gray-50 font-medium shadow-sm transition text-sm">
            <i class="fas fa-arrow-left mr-2"></i> Rudi Kwenye Manunuzi
        </a>
        <div class="flex flex-wrap gap-2">
            <button onclick="window.print()" type="button" class="bg-emerald-600 text-white px-5 py-2 rounded hover:bg-emerald-700 font-bold shadow-md transition text-sm">
                <i class="fas fa-print mr-2"></i> Chapisha
            </button>
            <a href="{{ route('manunuzi.risiti.pdf', $manunuzi) }}" class="bg-blue-600 text-white px-5 py-2 rounded hover:bg-blue-700 font-bold shadow-md transition text-sm text-center">
                <i class="fas fa-file-download mr-2"></i> Pakua PDF
            </a>
            <button onclick="shareManunuziRisiti()" type="button" class="bg-indigo-600 text-white px-5 py-2 rounded hover:bg-indigo-700 font-bold shadow-md transition text-sm">
                <i class="fas fa-share-alt mr-2"></i> Shiriki PDF
            </button>
        </div>
    </div>

    <div id="risiti-toast" class="print:hidden hidden fixed bottom-5 left-1/2 transform -translate-x-1/2 z-50 bg-gray-900 text-white px-4 py-2 rounded-lg shadow-lg text-sm max-w-[90vw] text-center"></div>

    <!-- Printable Receipt Area -->
    <div id="print-area" class="bg-white rounded-lg border border-gray-200 shadow-sm overflow-hidden print:border-none print:shadow-none print:rounded-none">
        @include('manunuzi.partials.risiti-body')
    </div>
</div>
@endsection

@push('styles')
<style>
    @media print {
        body * { visibility: hidden; }
        #print-area, #print-area * { visibility: visible; }
        #print-area {
            position: absolute;
            left: 0;
            top: 0;
            width: 100%;
            margin: 0;
            padding: 0;
        }
        body { background-color: white !important; }
        .print\:hidden { display: none !important; }
        #print-area h1 { font-size: 24px; margin-bottom: 5px; }
        #print-area h2 { font-size: 18px; }
        table { page-break-inside: avoid; }
        tr { page-break-inside: avoid; }
        @page { margin: 15mm; size: A4 portrait; }
    }
</style>
@endpush

@push('scripts')
<script>
    function risitiToast(message) {
        var el = document.getElementById('risiti-toast');
        if (!el) { window.alert(message); return; }
        el.textContent = message;
        el.classList.remove('hidden');
        setTimeout(function () { el.classList.add('hidden'); }, 3500);
    }

    async function shareManunuziRisiti() {
        var pdfUrl = '{{ route('manunuzi.risiti.pdf', $manunuzi) }}';
        var title = @json('Risiti ya Manunuzi - ' . $risiti_number);

        try {
            var response = await fetch(pdfUrl, { credentials: 'same-origin' });
            if (!response.ok) throw new Error('Imeshindwa kupakua risiti');
            var blob = await response.blob();

            var file = (typeof File !== 'undefined')
                ? new File([blob], @json('Risiti_' . (preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $risiti_number) ?: $manunuzi->id) . '.pdf'), { type: 'application/pdf' })
                : null;

            var canShareFile = false;
            try {
                canShareFile = !!(file && navigator.canShare && navigator.canShare({ files: [file] }));
            } catch (e) { canShareFile = false; }

            if (navigator.share && canShareFile) {
                try {
                    await navigator.share({ files: [file], title: title, text: title });
                    return;
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                }
            }

            if (navigator.share) {
                try {
                    await navigator.share({ title: title, text: title, url: pdfUrl + '?mode=view' });
                    return;
                } catch (e) {
                    if (e && e.name === 'AbortError') return;
                }
            }

            if (navigator.clipboard && navigator.clipboard.writeText) {
                await navigator.clipboard.writeText(pdfUrl + '?mode=view');
                risitiToast('Kiungo cha risiti (PDF) kimenakiliwa. Kishiriki na mtu unayetaka.');
            } else {
                risitiToast('Pakua PDF kisha uishiriki.');
            }
        } catch (e) {
            risitiToast(e.message || 'Hitilafu wakati wa kushare risiti');
        }
    }
</script>
@endpush
