@component('mail::message')
# Biashara Zimeunganishwa

Habari,

@if($secondary)
Biashara yenu (**{{ $secondaryCompany->company_name }}**) sasa ni sehemu ya kampuni kuu **{{ $mainCompany->company_name }}** kwenye MauzoSheet AI.

Data yenu yote imehifadhiwa kama ilivyo chini ya tawi lenu. Mtaendelea kuingia na akaunti yenu ya sasa na kuona taarifa za tawi lenu tu.
@else
**{{ $secondaryCompany->company_name }}** imeunganishwa kwenye kampuni yenu (**{{ $mainCompany->company_name }}**) na sasa ni tawi chini ya akaunti yenu kuu.

Data yote ya kihistoria imehifadhiwa, hamna miamala iliyopotea. Unaweza kubadilisha tawi au kuona Matawi Yote kwenye mfumo.
@endif

@component('mail::button', ['url' => url('/branches'), 'color' => 'green'])
Fungua Matawi Yangu
@endcomponent

Asante,
Timu ya MauzoSheet AI
@endcomponent
