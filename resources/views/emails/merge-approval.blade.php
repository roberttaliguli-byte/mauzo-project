@component('mail::message')
# Ombi la Kuunganisha Biashara

Habari,

**{{ $mainCompany->company_name }}** imeomba kuunganisha biashara yenu (**{{ $secondaryCompany->company_name }}**) kwenye akaunti yake kuu ya MauzoSheet AI.

Ukikubali:
- Biashara yenu itakuwa **tawi** chini ya kampuni kuu {{ $mainCompany->company_name }}.
- Data yenu yote (bidhaa, mauzo, madeni, wateja, wafanyakazi) itahifadhiwa kama ilivyo — hakuna kitakachofutwa wala kubadilishwa.
- Mtaendelea kuingia kwa akaunti/ziara yenu ya sasa, lakini mtaona tawi lenu tu.
- Mmiliki mkuu ataweza kubadilisha kati ya matawi na kuona muhtasari wa matawi yote (Matawi Yote).

Kubali au kataa ombi hili kwa kufungua kiungo salama hapa chini (unahitajika kuingia na akaunti ya biashara yenu). Kiungo kinaisha muda tarehe **{{ $expiresAt ? $expiresAt->format('d/m/Y H:i') : '-' }}** na kinaweza kutumika mara moja tu.

@component('mail::button', ['url' => $approveUrl, 'color' => 'green'])
Kagua na Jibu Ombi Hili
@endcomponent

Ikiwa haukuomba kuunganishwa huku, unaweza kupuuza barua pepe hii au kukataa ombi kwenye ukurasa utakaofunguka. Hakuna kitakachobadilika bila idhini yako.

Asante,
Timu ya MauzoSheet AI
@endcomponent
