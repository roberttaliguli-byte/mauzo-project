{{-- Shared receipt body: used by the on-screen receipt (Chapisha prints this). --}}
<!-- Top Accent Line -->
<div class="h-2 bg-emerald-600 w-full print:bg-gray-800"></div>

<div class="p-5 sm:p-8 md:p-10">
    <!-- Header -->
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center border-b border-gray-200 pb-4 md:pb-6 mb-5 md:mb-6 gap-3">
        <div class="min-w-0">
            <h1 class="text-xl sm:text-2xl font-bold text-emerald-700 uppercase tracking-wide break-words print:text-black">{{ $company->name ?? 'DUKA' }}</h1>
            <p class="text-xs sm:text-sm text-gray-500 mt-1 break-words print:text-gray-700">{{ $company->address ?? 'Anwani haijasajiliwa' }}</p>
            <p class="text-xs sm:text-sm text-gray-500 break-words print:text-gray-700">Simu: {{ $company->phone ?? '-' }}</p>
        </div>
        <div class="text-left md:text-right shrink-0">
            <h2 class="text-lg sm:text-xl font-bold text-gray-800 uppercase print:text-black">Risiti ya Manunuzi</h2>
            <div class="mt-2 inline-block max-w-full bg-emerald-50 border border-emerald-200 text-emerald-800 font-mono text-xs sm:text-sm font-bold px-3 py-1 rounded break-all print:bg-transparent print:border-gray-400 print:text-black">
                {{ $risiti_number }}
            </div>
        </div>
    </div>

    <!-- Meta Info Grid -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 md:gap-6 mb-6 md:mb-8 text-xs sm:text-sm">
        <div class="min-w-0">
            <span class="block text-gray-500 uppercase text-[10px] sm:text-xs font-bold tracking-wider mb-1 print:text-gray-700">Msaplaya</span>
            <span class="font-medium text-gray-900 text-sm sm:text-base break-words print:text-black">{{ $supplier ?? '--' }}</span>
        </div>
        <div class="min-w-0">
            <span class="block text-gray-500 uppercase text-[10px] sm:text-xs font-bold tracking-wider mb-1 print:text-gray-700">Simu ya Msaplaya</span>
            <span class="font-medium text-gray-900 text-sm sm:text-base break-words print:text-black">{{ $simu ?? '--' }}</span>
        </div>
        <div class="min-w-0">
            <span class="block text-gray-500 uppercase text-[10px] sm:text-xs font-bold tracking-wider mb-1 print:text-gray-700">Tarehe</span>
            <span class="font-medium text-gray-900 text-sm sm:text-base break-words print:text-black">{{ optional($date)->format('d/m/Y H:i') }}</span>
        </div>
        <div class="min-w-0">
            <span class="block text-gray-500 uppercase text-[10px] sm:text-xs font-bold tracking-wider mb-1 print:text-gray-700">Mhudumu</span>
            <span class="font-medium text-gray-900 text-sm sm:text-base break-words print:text-black">{{ $creator->name ?? 'System' }}</span>
        </div>
    </div>

    <!-- Items -->
    <div class="border border-gray-200 rounded-lg overflow-x-auto mb-6 md:mb-8 print:border-gray-300">
        <table class="w-full min-w-[560px] text-left text-sm">
            <thead class="bg-gray-50 text-gray-700 print:bg-gray-100 print:text-black border-b border-gray-200 print:border-gray-300">
                <tr>
                    <th class="px-5 py-3 font-bold uppercase tracking-wider">Maelezo ya Bidhaa</th>
                    <th class="px-5 py-3 font-bold uppercase tracking-wider text-center">Idadi</th>
                    <th class="px-5 py-3 font-bold uppercase tracking-wider text-right">Bei ya Kununua</th>
                    <th class="px-5 py-3 font-bold uppercase tracking-wider text-right">Jumla</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @forelse($displayItems as $line)
                <tr class="bg-white hover:bg-gray-50 transition print:hover:bg-transparent">
                    <td class="px-5 py-4 min-w-0">
                        <div class="font-bold text-gray-900 text-sm break-words print:text-black">{{ $line['jina'] }}</div>
                        <div class="font-bold text-emerald-600 text-xs mt-0.5 break-words print:text-emerald-700">{{ $line['aina'] }} - {{ $line['kipimo'] }}</div>
                    </td>
                    <td class="px-5 py-4 text-center font-medium text-gray-700 whitespace-nowrap print:text-black">{{ number_format($line['idadi'], 2) }}</td>
                    <td class="px-5 py-4 text-right font-medium text-gray-700 whitespace-nowrap print:text-black">{{ number_format($line['bei_nunua'], 2) }}</td>
                    <td class="px-5 py-4 text-right font-bold text-emerald-700 text-sm whitespace-nowrap print:text-black">{{ number_format($line['jumla'], 2) }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="4" class="px-5 py-8 text-center text-gray-500">Hakuna bidhaa kwenye risiti hii.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Summary & Notes -->
    <div class="flex flex-col md:flex-row justify-between items-stretch md:items-start gap-5 md:gap-8">
        <div class="flex-1 text-xs sm:text-sm text-gray-500 min-w-0">
            <h4 class="font-bold text-gray-700 mb-2 uppercase tracking-wider text-[10px] sm:text-xs">Maelezo ya Ziada</h4>
            <p class="mb-3 break-words">{{ $manunuzi->mengineyo ?? 'Hakuna maelezo ya ziada kwa manunuzi haya.' }}</p>
            <p class="text-[10px] sm:text-xs italic break-words"><i class="fas fa-info-circle mr-1"></i> Risiti hii ni uthibitisho wa manunuzi ya bidhaa na kuongezwa kwenye stock. Hakuna marejesho baada ya bidhaa kuingizwa kwenye mfumo.</p>
        </div>

        <div class="w-full md:w-80 bg-gray-50 rounded-lg p-4 sm:p-5 border border-gray-200 print:bg-transparent print:border-gray-300 shrink-0">
            <div class="space-y-3 text-xs sm:text-sm">
                <div class="flex justify-between items-center gap-3 text-gray-600 print:text-black">
                    <span>Jumla Ndogo:</span>
                    <span class="font-medium break-words">{{ number_format($total, 2) }}</span>
                </div>
                <div class="flex justify-between items-center gap-3 text-gray-600 print:text-black">
                    <span>Kodi (VAT 0%):</span>
                    <span class="font-medium">0.00</span>
                </div>
                <div class="border-t border-gray-300 pt-3 flex justify-between items-center gap-3">
                    <span class="font-bold text-gray-800 text-sm sm:text-base print:text-black uppercase">Jumla Kuu</span>
                    <span class="font-bold text-emerald-700 text-base sm:text-xl break-words print:text-black">TZS {{ number_format($total, 2) }}</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Signatures -->
    <div class="mt-10 md:mt-16 grid grid-cols-2 gap-6 md:gap-12 border-t border-gray-200 pt-6 md:pt-8 print:border-gray-300">
        <div class="min-w-0">
            <div class="border-b border-gray-400 w-full mb-2 h-10 md:h-12"></div>
            <p class="text-[10px] sm:text-xs text-gray-500 uppercase tracking-wider break-words print:text-gray-700">Sahihi ya Msaplaya / Mtoaji</p>
        </div>
        <div class="text-right min-w-0">
            <div class="border-b border-gray-400 w-full mb-2 h-10 md:h-12 ml-auto"></div>
            <p class="text-[10px] sm:text-xs text-gray-500 uppercase tracking-wider break-words print:text-gray-700">Sahihi ya Mpokeaji</p>
        </div>
    </div>
</div>

<!-- Footer -->
<div class="bg-gray-50 p-4 sm:p-6 text-center border-t border-gray-200 print:bg-transparent print:border-gray-300">
    <p class="font-bold text-gray-700 text-sm print:text-black">Asante kwa kufanya biashara nasi!</p>
    <p class="text-[10px] sm:text-xs text-gray-500 mt-1 break-words print:text-gray-700">Risiti iliyotengenezwa na mfumo wa <strong>{{ $company->name ?? 'Duka' }}</strong> - {{ now()->format('d/m/Y') }}</p>
</div>
