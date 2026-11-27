# E-mailová fronta

Nově vytvořená notifikace se uloží do fronty a ve stejném požadavku se
ihned zkusí odeslat právě její ID, bez čekání na cron nebo starší položky.
Platí to pro kalendář, zprávy trenérům i sportovcům, galerii a šetření.
Úspěch se zaznamená jako `done`, takže ji cron neodešle podruhé.
Při chybě transportu zůstane položka s chybou a naplánovaným dalším pokusem;
cron slouží jako záloha, doporučené spuštění je každou minutu.
Předání poštovnímu serveru nezaručuje okamžité doručení do schránky.

Volání musí být až po potvrzení aplikační transakce, jak to dělají
kalendářové i online tréninkové akce. Pokud je položka vytvořena uvnitř
transakce, nesmí se odeslat před jejím potvrzením: zůstane ve frontě
a situace se zaznamená do logu. Pracovník odmítne odesílání v transakci.
Návratová hodnota `enqueueEmailNotificationJob()` potvrzuje uložení
položky, nikoli její doručení; výsledek je vidět ve frontě a v logu.
Okamžité odesílání může prodloužit odpověď aplikace o dobu komunikace
s poštovním serverem, zejména při hromadných notifikacích.

Všechny notifikace ve frontě `email_notification_jobs` mají platnost 24 hodin
od vytvoření položky, nikoli od data tréninku. Po uplynutí této doby je
nelze odeslat automaticky ani ručně. Každé zpracování fronty nejprve
hromadně deaktivuje všechny dosud aktivní vypršelé položky: označí je jako
`failed`, s vyčerpaným počtem pokusů a důvodem v `last_error`. Vyřazení
není omezeno velikostí dávky, šablonou ani časem dalšího pokusu.
Stáří se kontroluje také při atomickém převzetí položky k odeslání.

V **Administrace → E-mailové notifikace** lze zobrazit frontu, jednotlivou
čekající platnou zprávu odeslat ihned nebo zrušit její budoucí odeslání.
Tlačítko **Trvale deaktivovat všechny e-maily starší 24 hodin** vyřadí
staré položky z celé fronty bez jakéhokoli odesílání, i při vypnuté frontě.
Deaktivované položky zmizí z výchozího aktivního přehledu a zůstanou
v historii neúspěšných / vyřazených pro kontrolu; nelze je obnovit k odeslání.
Zrušení je zaznamenáno jako `failed` s vyčerpanými
pokusy a důvodem `Odeslani zruseno administratorem.`. Právě zpracovávané
položky nelze takto zrušit ani znovu odeslat. Již odeslaný e-mail nelze
vzít zpět. Akce jsou chráněny přihlášením superadministrátora a CSRF,
jednotlivá použití se zaznamenávají do chybového logu bez obsahu e-mailu.

Pokud zůstane položka ve stavu `processing` déle než 5 minut, není znám
výsledek odeslání. Fronta ji proto označí jako neúspěšnou bez dalších pokusů
a zaznamená upozornění do chybového logu. E-mail tak mohl být doručen, ale
také mohl být ztracen. Chybu při zapsání úspěchu po odeslání zpracování
hlásí, místo aby zprávu zařadilo k opakování. Hromadná deaktivace
nemění právě odesílané ani již odeslané položky. Počet vyřazených položek
pracovník zaznamená do logu; nejsou součástí výsledků odesílací dávky.

Pravidlo platí jen pro tuto frontu, nikoli pro přímo odesílané e-maily
nebo nově vzniklé notifikace o starých událostech. Při diagnostice porovnejte
`created_at`, `updated_at`, `status`, `attempt_count` a `last_error`;
neobnovujte hromadně staré položky k opětovnému odeslání.
