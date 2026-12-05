# 99 – Otevřené otázky

Každá otázka čeká na **jednovětou odpověď od člověka** (doplňte za
`Odpověď:`). Dokud nejsou všechny zodpovězené, architekt nepíše feature
specifikaci ani `spec/10-interface.md`. U otázek jsou nabídnuté možnosti a
doporučení architekta (★). Odpovědět můžete i jinak.

Fakta, na která se otázky odkazují, jsou v `spec/01-eet-2-0-fakta.md`.

---

## Rozsah a architektura

**Q1 – Rozsah první verze balíčku.** Co má balíček umět?
- a) jen evidence tržeb: sestavení, podpis a odeslání datové zprávy, zpracování odpovědi, opakované zaslání ★
- b) jako a) + automatizovaná obnova pokladního certifikátu přes CA EET API (JWT)
- c) jako b) + generátor CSV pro import evidenčních jednotek do DIS+

Odpověď: první iterace A, zbytek zapiš do gh jako todo

**Q2 – Jeden, nebo více poplatníků v jedné instalaci?** Fakturační systém
typu SaaS obvykle eviduje tržby za více poplatníků (víc EIČ a certifikátů).
- a) jeden poplatník a jeden certifikát z configu
- b) víc poplatníků; certifikáty a údaje poplatníka (EIČ, evidenční jednotky, pokladní zařízení) spravuje balíček v DB ★
- c) víc poplatníků; balíček definuje contract (např. `CertificateResolver`) a úložiště implementuje hostitelská aplikace

Odpověď: B

**Q3 – Uložení pokladního certifikátu.** `.p12` od CA EET je v legacy formátu
(3DES), který se na OpenSSL 3 bez legacy provideru nemusí načíst.
- a) balíček při importu (Artisan příkaz / Action) `.p12` jednorázově převede a uloží šifrovaně přes Laravel `encrypt()` v DB; heslo k `.p12` se neukládá ★
- b) cesta k `.p12` + heslo v configu; načítá se při každém podpisu (vyžaduje legacy provider na serveru)
- c) obojí: config pro jednoduché instalace, DB pro více poplatníků

Odpověď: C

**Q4 – Persistence.** Má balíček vlastní tabulky a migrace pro tržby a pokusy
o odeslání (UUID, POK, chyby, varování, `X-Global-Transaction-Id`, čas)?
- a) ano: tržba + pokusy o odeslání, publikovatelné migrace ★ (nutné pro opakované zaslání do 48 h)
- b) ne, balíček je bezstavový a vrací výsledek; ukládání a opakování řeší hostitel

Odpověď: A

## Odesílání a opakování

**Q5 – Režim odeslání a opakované zaslání.** Doporučený tok: tržba se odešle
synchronně s mezní dobou odezvy. Když se nepotvrdí (timeout, výpadek, kód −1),
vrátí se výsledek „neodesláno“ a balíček naplánuje opakované zaslání přes frontu
(Laravel queue job) s backoffem. Platí to? A jaká je výchozí mezní doba odezvy
(zákonné minimum je 2 s; konfigurovatelná)?
- a) ano, výchozí mezní doba odezvy 2 s, opakování přes queue ★
- b) ano, ale opakování spouští jen plánovaný Artisan příkaz (scheduler), ne queue
- c) jiná výchozí hodnota mezní doby odezvy: ___ s

Odpověď: A, ale mezní doba odezvy 4s

**Q6 – Co když se tržbu nepodaří potvrdit do 48 h?** Povinnost zaslat zprávu
trvá i po 48 h.
- a) balíček zkouší dál bez limitu a po překročení 48 h jednou vyvolá event (např. `SaleOverdue`), aby hostitel mohl upozornit obsluhu ★
- b) po N neúspěšných pokusech přestane a vyvolá event; další pokus jen ručně

Odpověď: A

**Q7 – Klasifikace chyb.** Kódy 2, 3, 4, 6 a 7 jsou chyby ve zprávě, opakování
nepomůže. Kód −1, timeout, chybějící odpověď, HTTP 5xx a SOAP fault jsou
dočasné, opakuje se. Dokumentace nerozlišuje **kód 8** („technická chyba nebo
chyba dat“) ani neznámé (rezervované) kódy.
- a) kód 8 i neznámé kódy se opakují s omezeným počtem pokusů a pak se tržba označí jako odmítnutá ★
- b) kód 8 i neznámé kódy jsou konečné odmítnutí
- c) jinak: ___

Odpověď: A

**Q8 – Ověření podpisu potvrzovací zprávy.** Odpověď podepisuje správce daně
certifikátem I.CA.
- a) balíček podpis ověřuje; při neplatném podpisu POK nepřijme a tržbu vede jako nepotvrzenou (kořen I.CA dodává hostitel přes config nebo ho balíček přibalí) ★
- b) ověřuje, ale jen to zaznamená (`signatureVerified = false`) a POK přijme
- c) neověřuje (spoléhá na TLS)

Odpověď: A

## Data tržby

**Q9 – Kdo přiděluje pořadové číslo tržby?**
- a) hostitelská aplikace vždy předá `sequenceNumber` (typicky číslo dokladu) ★
- b) balíček generuje číselnou řadu (např. per pokladní zařízení) a hostitel ji může přepsat
- c) obojí, řízené configem

Odpověď: A

**Q10 – Dvojí odeslání (double submit).** Co udělat, když hostitel zaeviduje
tržbu se stejným jednoznačným kódem tržby
(`eic|id_jednotky|id_pokl|porad_cis|dat_trzby|celk_trzba`), jaký už balíček zná?
- a) vrátit existující tržbu a výsledek, nic znovu neposílat (idempotence) ★
- b) vyhodit doménovou výjimku `DuplicateSale`
- c) poslat znovu jako opakované zaslání

Odpověď: A

**Q11 – Storno a oprava.** Podle MF se storno posílá jako nová tržba se
zápornou částkou, technicky bez vazby na původní tržbu.
- a) balíček nabídne pomocnou Action `reverse(Sale $original, Amount $amount, …)`, která vytvoří zápornou tržbu a lokálně si uloží odkaz na originál (do EET se neposílá) ★
- b) žádná zvláštní API; hostitel prostě zaeviduje tržbu se zápornou částkou

Odpověď: A

**Q12 – Vstup částky.** Jak hostitel předá částku do hodnotového objektu
`Amount` (float je zakázaný)?
- a) celé číslo v haléřích (`Amount::fromHalere(8160)`) a desetinný řetězec (`Amount::fromString('81.60')`) ★
- b) jen haléře
- c) jen řetězec

Odpověď: A

## Prostředí a veřejný povrch

**Q13 – Prostředí a ochrany.** Config bude obsahovat `environment`
(`playground`/`production`) a výchozí mód (ostrý/ověřovací). Mají platit ochrany?
- a) ano: POK končící `-ff` nebo s `test="true"` se nikdy nevydává za platný POK, a balíček nabídne `Eet::fake()` pro testy hostitele (bez sítě) ★
- b) jako a) + odmítnout produkční endpoint, když `app()->environment()` není `production`
- c) bez ochran

Odpověď: A

**Q14 – Veřejný povrch kromě facade a Actions.** Co z tohoto chcete?
(víc možností)
- a) Artisan příkazy: import certifikátu, ověření spojení (ověřovací mód), ruční opakované zaslání nepotvrzených tržeb, výpis stavu ★
- b) eventy: tržba potvrzena / odmítnuta / nepotvrzena / po lhůtě 48 h ★
- c) HTTP routy (např. JSON API nebo administrace)
- d) Blade komponenta pro tisk POK a údajů EET na doklad
- e) překlady chyb a varování (cs, en) ★

Odpověď: A, B, E

**Q15 – Logování a retence.** Ukládat surové XML požadavku a odpovědi
(neobsahují osobní údaje zákazníků, ale obsahují certifikát)? Jak dlouho držet
historii pokusů?
- a) ukládat odpověď + `X-Global-Transaction-Id` vždy, surový požadavek jen při chybě; retenci řídí config (výchozí: neomezeně, mazání příkazem `eet:prune`) ★
- b) neukládat surové XML vůbec
- c) jinak: ___

Odpověď: A

---

## Potřebné rozhodnutí mimo `spec/` (zapisuje jen člověk)

Nejde o otázky ke specifikaci. Architekt na ně narazil a nemá práva je změnit:

- **N1** – `composer.json` vyžaduje jen `illuminate/support`. Odesílání a podpis
  potřebují minimálně `ext-dom`, `ext-openssl` a HTTP klienta (`illuminate/http`
  + Guzzle). Smí se tyto závislosti přidat? Má se XML-DSig napsat vlastními
  silami nad `ext-dom`/`ext-openssl` (doporučeno, protože rozsah podpisu je pevně daný), nebo
  použít knihovnu (např. `robrichards/xmlseclibs`)? **ext-dom a openssl přidány, závislosti přidává vždy člověk, napiš tedy co dále potřebuješ. XML-DSig vlastními silami**
- **N2** – `AGENTS.md` uvádí „Money, quantities and VAT rates are value objects“.
  EET 2.0 žádné údaje o DPH ani množství nepřenáší. Má se věta upravit?. **Upraveno člověkem**
- **N3** – `AGENTS.md` obsahuje placeholder „[modul pro evidenci tržeb … doplnit
  celý popis]“. **Architekt má povolení doplnit**
- **N4** – V `spec/` chybí `05-infrastructure.md` (podpůrná matice, CI). Architekt
  ho může doplnit, ale potřebuje zadání (podporované verze stojí v `AGENTS.md`). **otázka člověka: jsou k něčemu potřeba?**

---

## Kolo 2 – doplňující otázky (2026-11-15)

Při psaní `spec/11-*.md` a `spec/20-*.md` vyšla najevo místa, která odpovědi
Q1–Q15 nepokrývají. Specifikace je napsaná podle doporučení (★) a dotčená
pravidla jsou označená „*čeká na Qxx*“. Když doporučení potvrdíte, stačí
odpovědět „★“. Jinou odpověď architekt do specifikace zapracuje.

**Q16 – Legacy `.p12` od CA EET.** Ověřeno lokálně: PHP 8.5 s OpenSSL 3.6
playground `.p12` **nenačte** (`openssl_pkcs12_read` vrací `false` s chybou
„unsupported“). Certifikáty uvnitř jsou šifrované RC2-40, klíč 3DES. (R9)
- a) Balíček `.p12` načte, jen pokud to umí běhové prostředí. Jinak hlásí
  `UnsupportedLegacyFormat` a README popíše převod do PEM
  (`openssl pkcs12 -legacy …`). Balíček přijímá i PEM. ★
- b) Balíček obsahuje vlastní dekodér PKCS#12 v PHP (RC2-40 + 3DES), který
  funguje všude. Pohodlnější pro uživatele, ale jde o vlastní kryptografický
  kód, který musí projít bezpečnostní revizí.

Odpověď: A

**Q17 – Výběr certifikátu pro podpis (R16).** Pořadí: připnutý k pokladnímu
zařízení (jen když je platný) → platný certifikát poplatníka s nejpozdějším
`validTo` → certifikát z configu → `CertificateUnavailable`. Když připnutý
certifikát vyprší, balíček **přejde na další krok** místo zablokování
evidence. ★ Souhlasí?

Odpověď: nepotvrzuji

*Diskuze (kolo 3):* **Potřebuje každé pokladní zařízení vlastní certifikát?
Podle MF ČR ne.**
- Produkce, Přístupové a provozní informace v1.1, kap. 3.1: „V souladu se
  ZoET může každý poplatník požádat o jeden nebo více pokladních certifikátů.
  Rozhodnutí o počtu certifikátů a jejich přiřazení pokladnám je plně
  v kompetenci poplatníka.“
- Profil certifikátu obsahuje jen `CN = EIČ poplatníka`, žádné označení
  pokladního zařízení ani evidenční jednotky (Produkce 3.1.2, PG 3.1.5).
- Kritické kontroly EET ověřují vydavatele, platnost a podpis certifikátu.
  Vazbu certifikátu na `id_pokl` ani `id_jednotky` neověřují (Popis rozhraní
  2.2.3). Propustná kontrola porovnává jen EIČ (2.2.4 bod 1).
- Popis položek uvádí příklady s jedním certifikátem pro víc koncových zařízení
  (kap. 1.9 příklad 3: síť prodejen se společným serverem; příklad 4: webová
  aplikace jako jedno pokladní zařízení).

Jedním certifikátem tedy smí poplatník podepisovat zprávy ze všech svých
pokladních zařízení i jednotek. Víc certifikátů je jeho volba, např. aby při
ztrátě zařízení stačilo zneplatnit jeden. **Q17a – který model chcete?**
- a) Certifikát patří poplatníkovi. Pokladní zařízení si ho volitelně může
  připnout. Výběr podle pořadí výše. ★
- b) Certifikát patří poplatníkovi a připínání neexistuje. Vždy se použije
  platný certifikát poplatníka s nejpozdějším `validTo` (jednodušší).
- c) Připínání je povinné. Pokladní zařízení bez certifikátu nebo s prošlým
  certifikátem neodešle nic (`CertificateUnavailable`).

**Q17b – připnutý certifikát vypršel (platí jen pro a).**
- a) Použít platný certifikát poplatníka, evidence se nezastaví. ★
- b) Neodeslat (`CertificateUnavailable`) a nechat to na obsluze.

Odpověď Q17a: A

Odpověď Q17b: A

**Q18 – Výchozí hodnoty opakování (R40, R41).** Backoff `[60, 300, 900,
3600]` s, potom každých 3600 s bez limitu. Pro kód 8 a neznámé kódy nejvýš
3 pokusy, pak `Rejected`. Obojí lze změnit v configu. ★ Souhlasí, nebo jiné
hodnoty?

Odpověď: Souhlasí

**Q19 – Lokální validace (R20, R21).** Před uložením se kontroluje jen to, co
by systém EET odmítl kritickou chybou (masky XML schématu). Věcné nesrovnalosti,
na které EET reaguje jen varováním (např. `delegatingEic` rovné EIČ
poplatníka), se neblokují. ★ Nebo je chcete blokovat výjimkou?

Odpověď: nesouhlasím

*Diskuze (kolo 3):* **Jaké nesrovnalosti můžou nastat.** U každé zvolte
**B** = blokovat (výjimka, nic se neuloží ani neodešle), **V** = přijmout a
označit (tržba se odešle a hostitel dostane informaci předem, ne až z
odpovědi EET), **P** = jen propustit (rozhodne EET).

Nesrovnalosti, na které EET reaguje varováním:

| # | Nesrovnalost | Co říká MF ČR | Kdy je legitimní | Návrh |
|---|---|---|---|---|
| a | `delegatingEic` = EIČ poplatníka | Situace 1–3: položka „nesmí být vyplněna (ani stejným EIČ)“ (Popis položek 3.1); EET dá varování 7 | nikdy | **B** |
| b | `occurredAt` je víc než 2 h v budoucnosti oproti `now()` | varování 4; dřívější evidence jen u „dostatečně určité“ objednávky (P 1.11) | předem placená objednávka (vzácně, max. pár hodin) | **V** |
| c | `occurredAt` je víc než 2 roky staré | varování 5 | prakticky nikdy | **B** |
| d | `occurredAt` je před minimálním datem prostředí (produkce 1. 11. 2026, playground 1. 7. 2026) | varování 5 | nikdy (tehdy povinnost neexistovala) | **B** |
| e | číslo evidenční jednotky nemá tvar z DIS+ (méně než 2 číslice nebo nekončí na 1–4) | varování 6; MF píše „obvykle“, ne vždy | výjimečně | **V** (kontrolovat už při založení jednotky) |
| f | CN certifikátu ≠ EIČ poplatníka | varování 1 | při změně EIČ (P 1.5) | **V** (viz Q21) |

Nesrovnalosti, které EET vůbec nekontroluje (vyplývají z věcného popisu MF
ČR):

| # | Nesrovnalost | Co říká MF ČR | Návrh |
|---|---|---|---|
| g | `amountForLaterDrawing` nebo `drawnAmount` má jiné znaménko než `totalAmount` | částka se „promítne též do celkové částky“ (P 1.13, 1.14, příklady) | **B** |
| h | \|`amountForLaterDrawing` + `drawnAmount`\| > \|`totalAmount`\| | dtto | **B** |
| i | `totalAmount` = 0 | technicky lze; MF doporučuje rozdělit na dvě zprávy (P 5.4 př. 3) | **P** |
| j | storno (`reverse`) vyšší než původní tržba nebo součet storen nad originál | MF neřeší; u vratných obalů může vratka převýšit nákup | **P** |

Pravidla B v tabulce převezmu přesně, jak je potvrdíte. Pravidla V
přidají tržbě seznam lokálních nálezů (`Sale::preflightWarnings()`) a
vyvolají event.

Odpověď (např. „a B, b V, c B, …“): vše podle návrhu

**Q20 – Prostředí a mód uložené u tržby (R23).** Tržba si při vzniku uloží
`environment` a `mode` z configu a opakovaná zaslání je použijí, i když se
config mezitím změní. Tržba z playgroundu se tak nikdy nepošle do produkce.
Výchozí `environment` je `playground`. ★ Souhlasí?

*Diskuze (kolo 3):* **Jak se to projeví v praxi a v kódu.**

V kódu: `eet_sales` má sloupce `environment` (`playground`/`production`)
a `mode` (`live`/`verification`) vyplněné z configu při `register()`. Při
každém opakovaném zaslání (job, `eet:resubmit`) se endpoint a atribut
`overeni` berou **z tržby, ne z configu**. Config tedy ovlivňuje jen nově
vznikající tržby.

V praxi hostitelská aplikace nastaví `EET_ENVIRONMENT` v `.env` (vývoj a
staging `playground`, produkce `production`). Rozdíl nastane jen tehdy, když
se config změní a v databázi zůstanou nepotvrzené tržby:

1. *Přechod z playgroundu do ostrého provozu.* Firma testuje na
   produkčním serveru s playgroundem a pak přepne na `production`.
   Nepotvrzené testovací tržby se dál posílají na playground, kde jsou
   neškodné. **Bez uložení by se testovací tržby odeslaly do produkce
   a správce daně by je vedl jako skutečné tržby.**
2. *Opačně při ladění.* Admin dočasně přepne produkční server na
   `playground`. Nepotvrzené ostré tržby se dál posílají do produkce
   a evidenční povinnost se splní. **Bez uložení by dostaly fiktivní POK
   `…-ff` a povinnost by se tiše nesplnila.**
3. *Kopie produkční databáze na staging.* S uložením by staging posílal
   kopírované ostré tržby do produkce (duplicity, ale stejný jednoznačný
   kód tržby, takže je EET bere jako „zaslání téže tržby“). Řeší se
   vypnutím fronty na stagingu nebo příkazem k označení starých tržeb.
   Případná pojistka je otázka **Q20b**.

**Q20a – kde žije prostředí?**
- a) Globálně v configu, uložené u tržby. ★
- b) Per poplatník (sloupec u `eet_taxpayers`), aby SaaS mohl mít jednoho
  poplatníka na playgroundu a ostatní v produkci. Pozor: playground přijímá
  jen testovací certifikáty vydané pro tři testovací EIČ, takže skutečný
  poplatník tam své certifikáty nevyzkouší. Proto ★ a).

**Q20b – pojistka proti scénáři 3:** odmítnout opakované zaslání tržby
`production`, když běží aplikace mimo `app()->environment('production')`?
- a) ne ★
- b) ano

Odpověď Q20a: B

Odpověď Q20b: A

**Q21 – Import certifikátu (R14, R18).** `eet:certificate:import` bez
`--taxpayer` založí poplatníka podle CN certifikátu, pokud neexistuje.
Neshoda CN s EIČ poplatníka import nezablokuje (při změně EIČ je legitimní),
jen vypíše varování. ★ Souhlasí?

*Diskuze (kolo 3), přeformulováno.* Jde o dvě samostatné otázky.

**Q21a – Komu certifikát přiřadit, když to příkaz nezná?** Spustíte
`php artisan eet:certificate:import cesta/k/souboru.p12` a neuvedete
`--taxpayer`. V certifikátu je zapsané EIČ (např. `CZ00000019`). Když
poplatník s tímto EIČ v databázi ještě není:
- a) příkaz ho sám založí a certifikát mu přiřadí ★ (pohodlné první
  nastavení)
- b) příkaz skončí chybou „poplatník CZ00000019 neexistuje, založte ho“

**Q21b – Co když certifikát patří někomu jinému?** Spustíte import
s `--taxpayer=CZ00000019`, ale certifikát byl vydán pro `CZ683555118`.
Většinou jde o omyl (cizí soubor). Jediný legitimní případ podle MF ČR:
poplatníkovi se změnilo EIČ (např. z rodného čísla na VČP). Do vydání nového
certifikátu smí posílat tržby s **novým** EIČ podepsané **starým**
certifikátem (Popis položek 1.5). EET pak jen vrací varování 1.
- a) přijmout a vypsat varování ★
- b) odmítnout; výjimku povolit přepínačem `--allow-eic-mismatch`
- c) vždy odmítnout

Odpověď Q21a: A

Odpověď Q21b: A

**Q22 – Co maže `eet:prune` (R52).** Jen surové XML požadavků a odpovědí.
Tržby, pokusy, POK a metadata zůstávají navždy, protože jsou dokladem o
splnění evidenční povinnosti. ★ Nebo mazat i celé staré záznamy?

Odpověď: jen XML. celé záznamy nikdy nemazat

**Q23 – Důvěryhodné CA pro podpis odpovědi (R35).** Odpověď podepisuje
certifikát od I.CA (`I.CA Public CA/RSA 06/2022`). Certifikáty I.CA jsou na
ica.cz, které podle zadání nesmím používat jako zdroj, a v repozitáři nejsou.
- a) Hostitel nastaví `response_trust_store` (cestu k PEM). Bez ní
  `register()` skončí `InvalidConfiguration`. README řekne, odkud CA stáhnout. ★
- b) Člověk dodá PEM soubory I.CA a balíček je přibalí jako výchozí (vyžaduje
  vydání nové verze balíčku při rotaci CA).

Odpověď: Možnost volby A + B

**N1 – navazující: další závislosti pro první iteraci.** Kromě `ext-dom`
a `ext-openssl` kód potřebuje tyto části Laravelu. V hostitelské aplikaci
s `laravel/framework` už jsou, ale `composer.json` je má deklarovat:
`illuminate/database` (modely, migrace), `illuminate/queue` (job),
`illuminate/console` (příkazy), `illuminate/events`, `illuminate/encryption`
(šifrovaný klíč), `illuminate/cache` (zámek R43), `illuminate/translation`
a `illuminate/http` + `guzzlehttp/guzzle` (HTTP klient s timeoutem a
TLS). Všechny ve verzích `^12.0||^13.0`, Guzzle `^7.8`. Alternativa k
`illuminate/http` + Guzzle je `ext-curl` napřímo.
UUID v4 lze generovat bez další závislosti.

Odpověď: nainstalovano

---

## Kolo 4 (2026-11-15)

**Q24 – Rozpoznání prostředí certifikátu (R60).** Plyne z Q20a → B (prostředí
per poplatník). Když se poplatník přepne do produkce a v databázi má jen
playground certifikát, produkce by zprávu odmítla chybou 4. To je **konečné**
odmítnutí, tržba by skončila `Rejected`. Proto se certifikát jiného prostředí
pro podpis nevybere (R16) a pokus skončí `CertificateUnavailable`, který se
opakuje, dokud hostitel nenaimportuje správný certifikát.

Prostředí certifikátu se určuje z politiky (OID). **Nesoulad zdrojů:**
playground dokument uvádí `1.2.203.19122063.10.4.102.x.y`, ale skutečné
playground certifikáty ze zipu mají `1.2.203.19122063.10.2.102.0.1` (ověřeno
`openssl x509`). Produkční dokument uvádí `…10.1.102.x.y`.
- a) `…10.1.` = produkce, cokoli jiného = playground. ★ (spolehlivé i při
  dalších změnách testovacích OID)
- b) `…10.1.` = produkce, `…10.2.` nebo `…10.4.` = playground, jiné OID =
  import se odmítne (`InvalidCertificate`, nový důvod `UnknownPolicy`).

Odpověď: prostředí určuje aplikace používající tento balíček - nesoulad v certifikátech zatím nech na EET serveru, jelikož neexistuje spolehlivá dokumentace

---

## Kolo 5 – po revizi (reviewer + security, 2026-11-15)

Otázky vycházejí ze zpráv rolí reviewer a security. Úpravy, které jsou
jen upřesněním nebo plynou přímo ze zdrojů, architekt zapracuje bez dotazu.
Zde jsou jen rozhodnutí.

**Q25 – Odmítnutá tržba (navazuje na Q24).** Po chybě 4 (neplatný podpis:
certifikát jiného prostředí, zneplatněný nebo prošlý certifikát, chyba
podpisu v balíčku, ale i podvržená nepodepsaná chybová odpověď) je tržba
`Rejected` navždy. Opětovné `register()` se stejnými daty vrátí odmítnutou
tržbu (R26). Registrace s novým pořadovým číslem by vytvořila **jinou**
tržbu, a pokud EET originál ve skutečnosti přijal, vznikne dvojí evidence.
Povinnost zaslat přitom trvá (P 6). Obě role doporučují variantu A.
- a) **Ruční opětovné zaslání.**
  - Hostitel výslovně zavolá `Eet::resubmit($sale)` nebo
    `eet:resubmit --sale=ID`. Tržba přejde `Rejected → Unconfirmed` a odešle se
    se stejnými `Data`, novým UUID, `prvni_zaslani="false"` a nově vybraným
    certifikátem.
  - Nikdy se to nestane automaticky.
  - Povolené jen pro odmítnutí kódem 4, 8 nebo neznámým kódem. U kódů 2, 3, 6
    a 7 jsou chybná data a opakování nepomůže.
  - Vyvolá se event `SaleReopened` (auditní stopa).
  - `eet:status` vypíše odmítnuté produkční tržby a skončí kódem 1. ★
- b) jako a), ale povolené pro všechny kódy
- c) jako a) + prevence: po importu certifikátu nebo změně prostředí
  poplatníka se pošle zpráva v ověřovacím módu. Certifikát, na který EET
  v daném prostředí vrátí chybu 4, se při výběru přeskočí. Pokus pak skončí
  `CertificateUnavailable` (opakuje se), ne `Rejected`. Znamená to síťové
  volání navíc a novou tabulku. Doporučeno spíš jako pozdější issue.

Odpověď: A

**Q26 – Tržba uvízlá v `Pending`.** Když proces spadne mezi uložením tržby
a dokončením pokusu (OOM, deploy, timeout PHP-FPM), tržba zůstane `Pending`.
Job, `eet:resubmit`, `SaleOverdue` ani `eet:status` s ní nepracují, takže by
se nikdy neodeslala.
- a) `Pending` starší než `2 × response_timeout_ms` + 60 s (výchozí tedy
  68 s) se všude chová jako `Unconfirmed`. Další pokus má
  `prvni_zaslani="false"` jen tehdy, když už existuje záznam pokusu. ★
- b) jiná hranice: ___ s (konfigurovatelná)

Odpověď: A

**Q27 – Certifikát z configu u více poplatníků.** Dnes (R16 krok 3) se
certifikát z configu použije pro **každého** poplatníka, který nemá vlastní
platný certifikát. V instalaci s více poplatníky by tak tržby poplatníka B
podepsal klíč poplatníka A. EET by vrátil jen varování 1, POK vydal a tržba
by vypadala jako úspěšná. Tohle pravidlo jsem navrhl já, z vašich odpovědí
neplyne.
- a) Certifikát z configu se použije jen pro poplatníka, jehož EIČ se rovná
  CN certifikátu. Jinak výsledek `CertificateUnavailable`. ★
- b) Certifikát z configu se použije, jen když je v databázi právě jeden
  poplatník.
- c) Ponechat jak je.

Odpověď: Certifikát z konfigu se nepoužije nikdy

**Q28 – Kterému podpisu odpovědi věřit.** Potvrzení od EET podepisuje
certifikát vydaný `I.CA Public CA/RSA 06/2022`. Tatáž CA ale vydává
certifikáty i veřejnosti. Kdo ovládne spojení (podvržený endpoint, firemní
TLS proxy), může si koupit certifikát od I.CA a podepsat jím falešný POK.
Tržba by pak byla `Confirmed` a už by se nikdy znovu neposlala. Řešením je
ověřit i samotný podpisový certifikát EET. Dokumentace MF ale uvádí jen
vydavatele, ne subjekt, takže ho je potřeba zjistit ze skutečné podepsané
odpovědi z playgroundu.
- a) Smím poslat **jednu** zprávu v ostrém módu na playground se sdíleným
  testovacím certifikátem, z podepsané odpovědi zjistit subjekt
  (`organizationIdentifier`/`O`) a pravidlo ověřovat podle něj. Subjekt se
  pak dá změnit v configu. ★
- b) Připnout SHA-256 otisk veřejného klíče podpisového certifikátu
  (přesnější, ale při výměně certifikátu na straně EET je potřeba nové
  vydání balíčku nebo změna configu).
- c) Ponechat jen ověření vydavatele.

Odpověď: A

**Q29 – Heslo v příkazu `eet:certificate:import`.** Volba `--password=`
uloží heslo do historie shellu a je vidět v seznamu procesů.
- a) Volbu zrušit. Heslo se zadá jen skrytým vstupem, nebo přes
  `--password-stdin` pro automatizaci. ★
- b) Ponechat `--password=` a v README varovat.

Odpověď: A

> **Stav 2026-11-15:** Kola 1–5 jsou zodpovězená a zapracovaná do `spec/10`,
> `spec/11` a `spec/20` (pravidla R1–R70). Kolo 6 (Q30–Q33) je zapracované
> také; pravidla jsou nyní R1–R72. N4 je vyřešené: `spec/05-infrastructure.md`
> (pravidla R73–R89) napsal architekt 2026-11-15.
> Kolo 7 (Q34–Q39) je zapracované.

---

## Kolo 6 – po 2. revizi (reviewer + security, 2026-11-15)

**Q30 – Identita podpisového certifikátu EET podle prostředí.** Na playgroundu
podepisuje odpovědi certifikát `CN=NEOSTRE - playground prostredi EET`,
`organizationIdentifier=NTRCZ-72080043` (GFŘ). Produkční certifikát jsem
neviděl, ale nejspíš má stejný `organizationIdentifier`. Security upozornila,
že dnešní kontrola (jen `organizationIdentifier`) nerozliší odpověď
playgroundu od produkce. Útočník na spojení by mohl produkční tržbě podstrčit
pravé, GFŘ podepsané potvrzení z playgroundu. Proti tomu architekt i bez
otázky doplní pravidlo, že produkční tržba nikdy nepřijme odpověď
s `test="true"` ani POK `-ff` (opakuje se, není `Confirmed`). Otázka je, zda
navíc kontrolovat CN podle prostředí:
- a) Ano. Playground: CN = `NEOSTRE - playground prostredi EET`. Produkce:
  CN **nesmí** obsahovat „playground“, dokud se skutečné produkční CN nezjistí
  z první produkční odpovědi. Pak se doplní do configu
  `response_signer.production.common_name`. ★
- b) Ne. Stačí `organizationIdentifier` + pravidlo o `test`/`-ff`.

Odpověď: A

**Q31 – Znovuotevření i pro kódy 2, 3, 6, 7 (doplňuje Q25).** Chybová odpověď
EET není podepsaná, takže útočník na spojení může podstrčit `Chyba kod="3"`
a tržba skončí trvale `Rejected` bez nápravy. Balíček generuje zprávy validní
vůči XSD, takže tyto kódy by legitimně nastat neměly a jejich výskyt je sám
podezřelý.
- a) Povolit s výslovným příznakem: `resubmit($sale, force: true)` /
  `eet:resubmit --sale=ID --force`. Bez něj platí Q25 → A. `eet:status`
  hlásí i produkční `Rejected` s kódy 2/3/6/7. ★
- b) Ponechat Q25 → A beze změny.

Odpověď: A

**Q32 – Přednost certifikátů s CN = EIČ poplatníka (doplňuje Q17).** Kdo smí
importovat certifikáty, může poplatníkovi přidat cizí certifikát s pozdějším
`validTo` a ten se automaticky stane výchozím pro všechny nepřipnuté pokladny
(dnes jen lokální varování).
- a) Při výběru (R16 krok 2) mají přednost kandidáti s CN = EIČ poplatníka.
  Certifikát s jiným CN se použije, jen když je připnutý nebo když jiný
  kandidát není (legitimní případ změny EIČ). ★
- b) Ponechat dnešní pořadí.

Odpověď: A

**Q33 – Fake a testovací hooky mimo testy.** `Eet::fake()` nebo
`Eet::createMessageUuidsUsing()` zavolané omylem v produkci (seeder, tinker,
ladicí kód) by tiše potlačilo evidenci: tržby `Confirmed` bez odeslání.
- a) Obě metody vyhodí výjimku, když aplikace neběží v testech
  (`app()->runningUnitTests()`). Továrna UUID musí vracet platné UUID v4,
  jinak výjimka. ★
- b) Bez pojistky, jen varování v README.

Odpověď: A

---

## Kolo 7 – po 3. revizi (reviewer + security, 2026-11-15)

**Q34 – Pravidlo R72 (zákaz `register()` uvnitř DB transakce) a testy.**
Standardní testovací traity Laravelu (`RefreshDatabase`,
`DatabaseTransactions`) obalují každý test transakcí. R72 by proto v každém
testu hostitele i balíčku vyhodilo `ActiveDatabaseTransaction`, i pod
`Eet::fake()`. Pravidlo navrhla security (rollback hostitele by smazal doklad
o tržbě, kterou EET už přijal), v žádném zdroji není.
- a) Ponechat R72, ale počítat úroveň transakcí relativně k úrovni, kterou
  otevřel testovací trait (zaznamená se při `runningUnitTests()`). Mimo
  testy platí beze změny. ★
- b) R72 zrušit, jen varovat v README.
- c) Ponechat R72 beze změny a v README předepsat `DatabaseMigrations` nebo
  `DatabaseTruncation`.

Odpověď: A

**Q35 – Zámky a fronta: zpřísnit config, ale nerozbít testy.**
- Dnešní kontrola vyřadí jen cache driver `array`. Projde ale `null` (zámek
  vždy uspěje), `memo` nad `array` i `failover` s `array` zálohou, takže dva
  pokusy můžou běžet souběžně.
- Fronta s driverem `sync`, `deferred`, `background` nebo `null` ignoruje
  zpoždění nebo job zahodí. Při výpadku EET by `sync` opakoval pokusy každé
  4 s přímo v requestu pokladny.
- `resubmission.backoff` nemá spodní mez, takže `[1]` znamená pokus každou
  sekundu donekonečna.
- Výchozí cache v Testbench a v testech Laravelu je `array`, takže přísné
  pravidlo by rozbilo testy.

Možnosti:
- a) Zpřísnit, s výjimkou pro testy:
  - `lock_store` jen drivery `redis`, `database`, `memcached`, `dynamodb`,
    `file` (u `memo`/`failover` se kontroluje podkladový store);
  - `resubmission.connection` nesmí mít driver `sync`, `deferred`,
    `background` ani `null`;
  - hodnoty `backoff` ≥ 30 s;
  - při `runningUnitTests()` se povolí i `array` a `sync`. ★
- b) Zpřísnit bez výjimky; testy si nastaví `database` store a frontu samy.
- c) Ponechat jak je.

Odpověď: A

**Q36 – Potvrzení hodnot bez zdroje.** Reviewer upozornil, že tyto hodnoty
nejsou ve zdrojích MF ani ve vašich odpovědích. Navrhli je architekt nebo
security:
- allow-list hostitelů endpointů (`trzbyeet.gov.cz`, `pg.trzbyeet.gov.cz`;
  zdroj zakazuje jen IP adresu);
- config `proxy` a ignorování `HTTP(S)_PROXY` z prostředí;
- limit odpovědi 64 KiB (65 536 B) a vypnutá dekomprese (odpověď
  s `Content-Encoding` je `TransportError`);
- tolerance času `dat_prij` 600 s (rozsah 1–3600);
- vlastní úložiště důvěry: 1–10 certifikátů;
- `response_timeout_ms` nejvýš 60 000;
- `porad_cis = "OVERENI"` u ověření spojení;
- spodní mez backoffu 30 s (Q35).

Možnosti:
- a) Potvrzuji všechny. ★
- b) Potvrzuji kromě: ___

Odpověď: potvrzuji jako defaultní hodnoty, musí být upravitelné přes config

**Q37 – Storno originálu z jiného prostředí nebo módu.** `reverse()` dnes
založí storno v *aktuálním* prostředí poplatníka a módu configu. Když
originál vznikl na playgroundu (nebo v ověřovacím módu) a poplatník se mezitím
přepnul do produkce, odejde do produkce záporná tržba bez kladného protějšku.
Tržby se tím podhodnotí.
- a) `reverse()` vyhodí výjimku `ReversalEnvironmentMismatch`, když se
  prostředí nebo mód originálu liší od aktuálních. ★
- b) Storno se založí v prostředí a módu originálu.
- c) Ponechat jak je.

Odpověď: A

**Q38 – Produkční podpisový certifikát EET, dokud neznáme jeho CN.**
Dokud je `response_signer.production.common_name = null`, platí pro produkci
jen „GFŘ `organizationIdentifier` + CN bez slova playground“. Jiný certifikát
GFŘ od I.CA, například zaměstnanecký nebo kompromitovaný, by spolu
s útokem na spojení prošel.
- a) Při prvním produkčním `Confirmed` se u pokusu uloží subjekt a otisk
  podpisového certifikátu. `eet:status` hlásí varování a končí kódem 1,
  dokud existuje produkční poplatník a `production.common_name` je `null`.
  Totéž platí, když je nastavené vlastní `response_trust_store` a existuje
  produkční poplatník (testovací CA v produkci). ★
- b) Navíc automaticky připnout otisk prvního produkčního podpisového
  certifikátu (TOFU). Hrozí falešné poplachy při rotaci certifikátu GFŘ.
- c) Nic navíc.

Odpověď: A

**Q39 – Rozpoznatelnost tržeb z `Eet::fake()`.** Pod fake dostane produkční
tržba „platný“ POK `<uuid>-01`. Test spuštěný proti sdílené nebo staging DB
by tak vytvořil tržby k nerozeznání od skutečných.
- a) Pokusy pod fake se uloží s příznakem `is_fake = true` (sloupec
  v `eet_submission_attempts` i `eet_sales`). `hasValidConfirmationCode()` se
  nemění, aby šla testovat i kladná větev. `eet:status` hlásí fake tržby
  v produkčním prostředí. ★
- b) Nic navíc (guard `runningUnitTests()` stačí).

Odpověď: A

---

## Kolo 8 – po revizi implementace (reviewer + security, 2026-11-15)

**Q40 – `float` v `src/`.** AGENTS.md říká „`float` is forbidden in `src/`“.
Implementace má float na třech místech, nikde u peněz:
- délka pokusu (`hrtime` / 1 000 000) a TTL zámku (`ceil`) – implementer je
  převede na celočíselné `intdiv()`, tady rozhodnutí potřeba není;
- **timeout pro Guzzle:** volba `timeout` se zadává v sekundách jako float
  (4000 ms → `4.0`); bez floatu ji nastavit nejde a testy ji kontrolují (R32).

Možnosti:
- a) Člověk upraví větu v AGENTS.md na „`float` is forbidden for money and
  quantities in `src/`“; technická převodní hodnota pro Guzzle je pak
  povolená. ★
- b) Pravidlo zůstane beze změny; timeout pro Guzzle je jediná výjimka,
  výslovně okomentovaná v kódu.

Odpověď: agents.md upraveno

---

## Kolo 9 – po kontrolní revizi oprav (reviewer + security, 2026-11-15)

Kontext: oprava limitu velikosti odpovědi přidala Guzzle volbu
`CURLOPT_MAXFILESIZE_LARGE`. Guzzle 8 ji odmítá u **každého** požadavku
a široký `catch (Throwable)` to tiše převedl na „chybu spojení“. V produkci
by se tak nikdy nic neodeslalo, přestože testy byly zelené, protože
`Http::fake()` skutečný cURL handler obchází. Volbu implementer odstraní
(to rozhodnutí nepotřebuje). Zbývají tři otázky.

**Q41 – Výjimky, které nejsou chybou přenosu.** Programátorská nebo
konfigurační chyba (`InvalidArgumentException` z Guzzle, `TypeError`, …)
během odesílání:
- a) Jako `TransportError` se uloží jen skutečné chyby přenosu
  (`TransferException` z Guzzle, `HttpClientException` z Laravelu, příliš
  velká odpověď). Ostatní výjimky propadnou ven, aby byla chyba hned vidět.
  Tržba zůstane `Pending` a po hranici R63 ji zachrání `eet:resubmit`. ★
- b) Vše jako `TransportError` s kategorií `connection` (dnešní stav; chybu
  skryje).
- c) Ostatní výjimky jako `TransportError` s novou kategorií `internal`
  (opakuje se, ale je v `eet:status` odlišitelná).

Odpověď: A

**Q42 – Test se skutečným cURL handlerem.** Žádný dnešní test neprochází
skutečným odesláním přes Guzzle, takže podobnou chybu by nic nezachytilo.
- a) Tester přidá integrační testy transportu proti lokálnímu HTTP serveru na
  `127.0.0.1` (PHP built-in server spuštěný testem), bez `Http::fake()`:
  běžná odpověď, limit velikosti s `Content-Length` i bez něj, přesměrování,
  timeout. `spec/05` R77 se upřesní, že smyčka `127.0.0.1` není síťový
  přístup. ★
- b) Ne, stačí ruční ověření na playgroundu před vydáním.

Odpověď: A

**Q43 – Globální middleware HTTP klienta hostitele.** Dnes se izolují jen
`Http::globalOptions()`. Globální middleware hostitele (`Http::globalMiddleware()`)
se na požadavky EET dál uplatní: může přidat hlavičky nebo změnit proxy či
ověření TLS. Laravel 12.71+ i 13.40+ má `Http::withoutGlobalConfiguration()`,
které odstraní globální volby **i** middleware a zachová `Http::fake()`.
- a) Požadavky na EET se sestavují úplně bez globální konfigurace hostitele
  (volby i middleware). Hostitel je pak nemůže logovat přes svůj middleware,
  ale může dál použít eventy `RequestSending`/`ResponseReceived`. ★
- b) Izolovat jen volby (dnešní stav), middleware nechat, v README upozornit.

Odpověď: A

---

## Kolo 10 – po poslední kontrolní revizi (reviewer + security, 2026-11-15)

Stav: `composer test` je zelený (651/651). Vážná chyba transportu je
opravená a ověřená na Guzzle 7 i 8. Security: nízké riziko, lze commitnout.
Reviewer: schváleno po opravách. Implementer **vyčerpal limit 8 opravných
iterací** (AGENTS.md), proto potřebuji rozhodnutí, jak pokračovat.

Zbývající nálezy:
- **N1 (reviewer):** na Guzzle 8 se timeout po přijetí hlaviček s HTTP ≥ 400
  (např. SOAP fault s 500) uloží jako `TransportError`/`connection` místo
  `Timeout`. Oba výsledky se opakují, tržba se neztratí, jen je chybná
  kategorie (R32, R33). Oprava: číst errno z `on_stats` + test.
- **N2 (security):** nepodepsaná `Chyba` se syntakticky platným, ale
  nemožným datem (`2026-13-45T25:61:61+01:00`) projde maskou a shodí pokus
  výjimkou místo `TransportError` (R65). Tržba zůstane `Pending`. Útočník musí
  mít pozici EET serveru nebo prolomit TLS. Oprava: striktní kontrola data
  + test.
- **N3 (reviewer):** zbytečný callback `progress` na Guzzle 7 zdrží zastavení
  příliš velké odpovědi až o 2 s (limit sám vynutí `sink`). Oprava: odstranit.

**Q44 – Jak dokončit zbývající nálezy N1–N3?**
- a) Povolit implementerovi **jednu další opravnou iteraci navíc** jen pro
  N1–N3; tester předem doplní testy (5xx s pauzou po hlavičkách, nemožné
  datum). Pak krátká kontrola a commit. ★
- b) Commitnout teď a N1–N3 zapsat do GitHub issues na pozdější opravu.
- c) Přijmout N1 jako známé chování (jen kategorie), opravit jen N2 a N3
  podle a).

Odpověď: A

**Q45 – Jedna problémová tržba zastaví celý `eet:resubmit`.** Když u jedné
tržby propadne neočekávaná výjimka (Q41 → A), smyčka v `eet:resubmit` skončí
a tržby s vyšším ID se v tom běhu nezpracují. Protože se řadí podle ID,
opakuje se to v každém běhu a pojistka R63 je pro ostatní tržby zablokovaná.
- a) Příkaz zachytí výjimku u každé tržby zvlášť, nahlásí ji (`report()`,
  ID tržby ve výstupu), pokračuje dalšími tržbami a skončí kódem `1`. Mimo
  příkaz (register, job) platí Q41 beze změny. ★
- b) Ponechat; první výjimka ukončí příkaz.

Odpověď: A

---

## Kolo 11 – po závěrečné kontrole (reviewer + security, 2026-11-16)

Reviewer i security celou sadu změn **schválili ke commitu** (`composer test`
zelený, 659/659 na Guzzle 8.5 i 7.15.2). Zbyly drobné neblokující nálezy:
- **D1:** `dat_prij`/`dat_odmit` s rokem `0000` nebo `9999` a offsetem
  projde kontrolou data. Na MySQL/PostgreSQL by insert pokusu nejspíš selhal
  výjimkou (útočník musí být server EET za ověřeným TLS). Oprava: omezit rok
  v R65, např. 1000–9998.
- **D2:** kontrola data odmítá `-00:00` a `T24:00:00`, ačkoli xs:dateTime je
  připouští. EET je v praxi neposílá.
- **D3:** v `eet:resubmit` jsou `refresh()` a upozornění na lhůtu
  (`SaleOverdue`) mimo zachytávání výjimek po tržbách. Výjimka z listeneru
  hostitele zastaví jen aktuální běh.
- **D4:** test pro R53 neověřuje, že se `report()` skutečně zavolá, a pokrývá
  jen běh bez `--sale`.

**Q46 – Co s drobnostmi D1–D4?**
- a) Commitnout teď do PR #4 (původní repo) a D1–D4 zapsat jako jedno GitHub issue
  („hardening po první iteraci“) na další iteraci. ★
- b) Opravit je ještě před commitem (další kolo tester → implementer →
  kontrola).

Odpověď: A

---

## Kolo 12 – CI na PR #4 (původní repo) po commitu implementace (2026-11-16)

CI selhalo ve všech 25 liniích (lokálně je vše zelené). Tři nezávislé
příčiny, žádná nesouvisí s logikou EET:
- **C1 – type coverage (Linux, prefer-stable):** CI nainstalovalo
  `phpstan/phpstan` **2.3.6** (lokálně 2.3.5). `pestphp/pest-plugin-type-coverage`
  5.1.0 s ním padá (`Call to undefined method AnalyserResult::getCollectedData()`).
  Nekompatibilita dvou cizích nástrojů.
- **C2 – PHPStan jen na Windows (prefer-stable):** 8× „Call to function
  is_string() with string will always evaluate to true“ / „Result of || is
  always false“ v `ImportCertificateCommand`, `PruneCommand`, `VerifyCommand`.
  Na Linuxu se stejnou verzí PHPStan projde. Oprava je v kódu (implementer).
- **C3 – testy na nejnižších verzích (prefer-lowest, např. Laravel 13.40,
  Carbon 3.8.4):** několik testů selže (`ImportCertificateTest`: čas posunutý
  o 3600 s, `ResponseOutcomeTest`: „false is true“). Je potřeba diagnostika
  a oprava v kódu, případně v testu.

**Q47 – C1: nekompatibilní PHPStan 2.3.6 s pluginem type coverage.**
`composer.json` mění jen člověk.
- a) Dočasně omezit vývojovou závislost: přidat do `require-dev`
  `"phpstan/phpstan": "^2.1.32 <2.3.6"` (nebo `!=2.3.6`) a otevřít issue na
  odstranění, až plugin vydá opravu. ★
- b) Počkat na opravu pluginu; do té doby nechat CI červené.

Odpověď: A

**Q48 – C2 a C3: kdo a v jakém rozsahu opraví.** Implementer už vyčerpal
8 iterací i povolenou iteraci navíc.
- a) Povolit nové, samostatné opravné kolo jen pro CI selhání C2 a C3
  (nejvýš 3 iterace). Implementer diagnostikuje příčiny na nejnižších
  verzích (lokálně `composer update --prefer-lowest` ve scratch kopii)
  a na Windows. Kde je chyba v testu, předá ji testerovi. Pak krátká kontrola
  a push. ★
- b) Jiný postup: ___

Odpověď: A

---

## Kolo 13 – zbylá selhání CI (2026-11-16)

Po opravách C2 a C3 prochází 14 z 25 linií (všechny Linux prefer-lowest
i linie s OpenSSL legacy). Zbývá:
- **9 Windows linií:** jeden test (R18 – skrytý dotaz na heslo). Opravuje
  implementer v poslední iteraci kola pro CI (Q48).
- **C4 – PHPStan na Windows (P8.3, Laravel 12, prefer-lowest):** dvakrát po
  sobě `rename(...\testbench-core\laravel\bootstrap\cache\services.php):
  Access is denied`. Paralelní procesy PHPStanu (Larastan v nich startuje
  aplikaci Testbench) na Windows současně přepisují stejný soubor. Nejde
  o chybu kódu balíčku; řeší se nastavením nástroje nebo workflow.
- **C5 – type coverage (P8.3, Laravel 13, prefer-stable, Linux):** proces
  skončil kódem 255 bez výpisu; ostatní linie se stejnými verzemi prošly.
  GitHub opakování jednotlivé linie nepovolil – ověří se dalším pushem.

**Q49 – C4: paralelní PHPStan na Windows.**
- a) Devops upraví workflow: na Windows liniích spustí PHPStan bez
  paralelních procesů (např. `vendor/bin/phpstan analyse --debug`, který
  paralelizaci vypne). Linux zůstává paralelní. `spec/05` R76 se upřesní. ★
- b) Člověk omezí paralelizaci globálně v `phpstan.neon.dist`
  (`parallel: maximumNumberOfProcesses: 1`); zpomalí analýzu všude.

Odpověď: A

---

## Kolo 14 – náhodné selhání type coverage (2026-11-16)

Po mergi PR #4 (původní repo) selhala na `main` jedna linie (P8.4, Laravel 13,
prefer-lowest) v kroku Type Coverage: `pest-plugin-type-coverage` při
paralelním zpracování (Pokio fork) poškodil vlastní cache
`vendor/pestphp/pest-plugin-type-coverage/.temp/v3.php` (`ParseError`,
exit 255). Opakovaný běh prošel. Stejné selhání se dříve objevilo na jiné
linii (P8.3, Laravel 13, stable). Chyba je v cizím pluginu, ne v balíčku.

**Q50 – Jak řešit náhodné pády type coverage?**
- a) Devops upraví krok Type Coverage tak, aby nebyl náchylný na souběh
  (spustit bez paralelizace, pokud to plugin umožňuje, a před během smazat
  `.temp` cache pluginu). Zároveň GitHub issue, aby se úprava vrátila, až
  plugin chybu opraví. ★
- b) Nechat jak je; při náhodném pádu linii ručně spustit znovu.

Odpověď: A

**Q51 – Přejít jen na Pest 5 (a tím zrušit PHP 8.3)?** Pest 5 i
`pest-plugin-type-coverage` 5 vyžadují **PHP ^8.4**. Na PHP 8.3 funguje jen
Pest 4, jehož plugin type coverage (4.0.0–4.0.4) má chybu se zámkem cache
(Q50). Pouze Pest 5 tedy znamená zvednout `"php": "^8.3"` na `"^8.4"`
a vyřadit 8 linií PHP 8.3 z CI (podpůrná matice v AGENTS.md a `spec/05`
R73). Pro hostitele na PHP 8.3 je to **breaking change**. PHP 8.3 má
bezpečnostní podporu do konce roku 2027, produkce EET 2.0 startuje
1. 1. 2027 a část hostitelů na 8.3 ještě bude.
- a) Ponechat PHP 8.3 a Pest 4 i 5; náhodné pády řeší úprava kroku
  Type Coverage z PR #8 (původní repo; CI tam prošlo ve všech 25 liniích). Zrušení PHP 8.3
  zvážit až po skončení jeho podpory. ★
- b) Zrušit PHP 8.3: `php ^8.4`, Pest jen `^5.0` (+ pest-plugin-laravel
  a type-coverage `^5.0`), matice bez PHP 8.3, úprava z PR #8 se pak může
  vrátit. Mění člověk (`composer.json`, AGENTS.md); architekt upraví
  `spec/05`, devops workflow; zapsat do CHANGELOG jako breaking.

Odpověď: A

---

## Kolo 15 – obnova pokladního certifikátu přes CA EET API (issue #2 v původním repu, 2026-11-16)

Fakta: `spec/01-eet-2-0-fakta.md` kap. 5 a 6, `caeetapi_jwt.yml`. Navazuje
na import a výběr certifikátu ve `spec/11-poplatnik-a-certifikat.md`
(R9–R16, R69, R70). Dokud nejsou odpovědi, architekt nepíše
`spec/12-obnova-certifikatu.md` ani změny v `spec/10-interface.md`.

**Q52 – Které prostředí CA EET API a které certifikáty?** Balíček má dvě
prostředí (playground, produkce), CA EET API tři (test `ca.test.caeet.gov.cz`,
zkušební `ca.zkus.caeet.gov.cz`, produkce `ca.caeet.gov.cz`). Zdroje neříkají,
které API obnovuje playground certifikáty, a prostředí certifikátu balíček
spolehlivě pozná jen podle politiky `…10.1.…` = produkce (R60).
- a) Obnovují se jen produkční certifikáty (politika
  `1.2.203.19122063.10.1.…`) přes produkční API. Playground certifikáty
  (včetně sdílených testovacích ze zipu) se nikdy neobnovují. URL API je
  v configu (`renewal.endpoint`, výchozí produkce) s allowlistem hostitelů
  podle vzoru R66 (výchozí všechny tři hostitele CA EET), proxy se sdílí
  s `proxy`. ★
- b) Podle prostředí poplatníka (R59): produkce → produkční API,
  playground → zkušební API.
- c) Obojí jen podle configu; balíček prostředí certifikátu neřeší.

Odpověď: A (dle doporučení, 2026-11-16)

**Q53 – Jak se obnova spouští?** Balíček zatím sám nic neplánuje (10-interface
kap. 9).
- a) Nový příkaz `eet:certificate:renew {--taxpayer=*} {--certificate=*}
  {--dry-run}`, který hostitel naplánuje (README doporučí denně). Projde
  certifikáty v okně obnovy (Q54) a obnoví je. K tomu facade metoda
  `Eet::renewCertificate($certificate)` pro ruční obnovu jednoho
  certifikátu (i mimo okno). ★
- b) Jako a), ale balíček příkaz sám zaregistruje do scheduleru.
- c) Jen facade metoda; procházení a plánování řeší hostitel.

Odpověď: A (dle doporučení, 2026-11-16)

**Q54 – Kdy je certifikát v okně obnovy?** CA doporučuje 2–3 týdny před koncem
platnosti; obnovovaný certifikát musí být při volání platný.
- a) Config `renewal.days_before_expiry`, výchozí `21`, platné hodnoty
  int 1–365. V okně je certifikát, pro který `validTo − now() ≤ N dní`. ★
- b) Výchozí `14`.
- c) Pevně 21 dní bez configu.

Odpověď: A (dle doporučení, 2026-11-16)

**Q55 – Které certifikáty poplatníka se obnovují?** Poplatník může mít víc
platných certifikátů (R16), některé připnuté, některé s CN ≠ EIČ (R14).
- a) Každý platný a použitelný (R69) certifikát v okně obnovy, který ještě
  nemá nástupce. Nástupce = certifikát uložený obnovou z něj (balíček si
  vazbu předchůdce → nástupce pamatuje). Certifikát importovaný ručně se za
  nástupce nepovažuje. ★
- b) Jen certifikáty, které by se podle R16 právě použily k podpisu
  (připnuté + vybraný certifikát poplatníka).
- c) Jen certifikáty, které hostitel výslovně označí pro automatickou obnovu
  (opt-in, nový sloupec / metoda).

Odpověď: A (dle doporučení, 2026-11-16)

**Q56 – Uložení stavu žádosti a souběh.** Mezi `renew`, vydáním,
`claim-download` a `ack-download` může proces spadnout. Nevyzvednutý
PKCS#12 se po 30 dnech smaže.
- a) Nová tabulka `eet_certificate_renewals` (certifikát, `reqId`, stav,
  důvod chyby, časy). Další běh pokračuje v rozdělané žádosti. Před novou
  žádostí se balíček zeptá `GET /request/not-finished`, aby nevznikla
  duplicitní žádost. Souběh dvou běhů brání cache zámek na certifikát
  (`lock_store`, R43). ★
- b) Bez tabulky; stav se vždy zjistí z `GET /request/not-finished`.

Odpověď: A (dle doporučení, 2026-11-16)

**Q57 – Čekání na vydání (`INPROCESS`).**
- a) Příkaz / facade metoda čeká synchronně podle `pollAfterSeconds`
  (`Retry-After`) až do `renewal.max_wait_seconds` (výchozí `120`). Když
  certifikát do té doby není vydaný, žádost zůstane rozdělaná a dokončí ji
  další běh. ★
- b) Přes frontu: job se znovu zařadí se zpožděním `pollAfterSeconds`.

Odpověď: A (dle doporučení, 2026-11-16)

**Q58 – Stažený PKCS#12 nejde načíst (legacy formát) nebo neprojde
kontrolou.** Zdroje neříkají, zda API vrací PKCS#12 ve stejném legacy
formátu jako DIS+. Bez legacy provideru by import skončil
`UnsupportedLegacyFormat` (R9, R70). PKCS#12 ani heslo se nesmí ukládat do
cache ani logů.
- a) `ack-download` se pošle **až po** úspěšném uložení nového certifikátu
  (commit). Když import selže, ack se nepošle, žádost zůstane `DELIVERING`
  (stáhnout jde znovu až do 30 dnů od vydání), nic se neuloží, vyvolá se
  event selhání a `eet:status` to hlásí. Stažený PKCS#12 se nikam
  neukládá. ★
- b) Jako a), ale balíček před `POST /request/renew` odmítne obnovu, když
  `supportsLegacyPkcs12()` vrací `false`.
- c) Stažený PKCS#12 uložit zašifrovaný encrypterem a import zopakovat
  později (v rozporu s doporučením CA neukládat).

Odpověď: A (dle doporučení, 2026-11-16)

**Q59 – Kontrola nového certifikátu.** Co musí nový certifikát splnit, aby se
uložil (jinak postup podle Q58 a)?
- a) Stejné CN jako obnovovaný certifikát, klíč patří k certifikátu (R10),
  `validTo` je pozdější než u obnovovaného a sériové číslo i platnost
  odpovídají metadatům `certificate` z odpovědi. ★
- b) Jen běžná kontrola importu (R10); CN se nekontroluje.

Odpověď: A (dle doporučení, 2026-11-16)

**Q60 – Připnutí a starý certifikát po obnově.** Připnutý certifikát má
v R16 přednost, takže bez zásahu by se nový certifikát u pokladního zařízení
použil až po vypršení starého.
- a) Ve stejné transakci, ve které se uloží nový certifikát, se připnutí
  všech pokladních zařízení přepne ze starého na nový. Starý certifikát
  zůstane uložený (nic se nemaže); R16 bez připnutí stejně vybere nový
  (pozdější `validTo`). ★
- b) Připnutí se nemění; hostitel ho může přepnout sám po eventu.

Odpověď: A (dle doporučení, 2026-11-16)

**Q61 – Chyby API a opakování.**
- a) Dočasné chyby (síť, timeout, 429, 500) → žádost / pokus zůstane
  a zkusí se při dalším běhu, dokud certifikát platí. Konečné chyby
  (`REJECTED`, 400, 401, 404, 409 mimo očekávaný stav) → event selhání
  s důvodem a automatika pro tento certifikát se zastaví. Znovu jen ručně
  (`eet:certificate:renew --certificate=ID` nebo facade metoda). ★
- b) Konečné chyby také zkoušet znovu při každém běhu.

Odpověď: A (dle doporučení, 2026-11-16)

**Q62 – Eventy a hlášení.**
- a) Eventy `CertificateRenewed` (starý + nový certifikát)
  a `CertificateRenewalFailed` (certifikát + důvod jako enum
  `RenewalProblem`), vyvolané po commitu. `eet:status` navíc skončí kódem 1,
  když některý certifikát vyprší do `renewal.days_before_expiry` dní a nemá
  nástupce, nebo jeho obnova skončila konečnou chybou. ★
- b) Jen eventy, `eet:status` se nemění.

Odpověď: A (dle doporučení, 2026-11-16)

**Q63 – Parametry JWT.** Zdroje: RS256, `x5t#S256`, `iat` a `exp`,
`exp − iat ≤ 5 min`; OpenAPI připouští i prázdný payload, Postupy CA
vyžadují `iat`/`exp`.
- a) Nový token pro každé volání API, hlavička `{"alg":"RS256","typ":"JWT",
  "x5t#S256":…}`, payload jen `{"iat": now, "exp": now + 60}`. Bez nové
  Composer závislosti (podpis přes `ext-openssl`). ★
- b) `exp = now + 300` (maximum), jinak jako a).

Odpověď: A (dle doporučení, 2026-11-16)

**Q64 – Ověřování bez GitHub Actions.** Člověk 2026-11-16 vypnul Actions
kvůli spotřebě. DoD (AGENTS.md bod 1) a `spec/05` počítají s 25 liniemi CI;
lokálně jde ověřit jen jedna verze PHP na macOS.
- a) Během práce ověřovat lokálně (`composer test`, navíc
  `composer update --prefer-lowest` v dočasné kopii). Před mergem PR člověk
  Actions jednorázově zapne pro jeden běh celé matice. ★
- b) Ověřovat jen lokálně a mergovat bez CI; Windows a další verze se
  neověří.

Odpověď: A (dle doporučení, 2026-11-16)

---

## Kolo 16 – doplňující otázky k obnově certifikátu (2026-11-16)

Vyplynuly při psaní `spec/12-obnova-certifikatu.md`. Spec je napsaná podle
★; tester začne až po odpovědích.

**Q65 – Neznámá neukončená žádost v CA.** `GET /request/not-finished`
vrací všechny neukončené žádosti pro EIČ, i ty, které balíček nezná: podal
je jiný systém poplatníka, člověk v DIS+, nebo balíček sám, když spadl mezi
`POST /request/renew` a uložením `reqId`. Ze stavu žádosti nejde poznat, ke
kterému certifikátu patří.
- a) Novou žádost nepodat, obnova zůstane `Requesting` s dočasným
  problémem `UnknownPendingRequest` (s `reqId`), `eet:status` skončí kódem 1.
  Vyřeší člověk (dokončí žádost v DIS+, nebo počká na její ukončení). Cizí
  žádost se nikdy nepřevezme, aby ji balíček nesebral jinému systému. ★
- b) Neznámou žádost převzít, když je právě jedna a lokální obnova je
  `Requesting` po dočasném problému (pravděpodobně vlastní po pádu).
- c) Neznámé žádosti ignorovat a podat novou (riziko dvou certifikátů).

Odpověď: A

**Q66 – Timeout jednoho volání CA EET API.** Zdroje ho neuvádějí;
`response_timeout_ms` (4 s) patří k evidenci tržeb.
- a) Nový config `renewal.timeout_ms`, výchozí `10000`, platné hodnoty
  int ≥ 1000. ★
- b) Použít `response_timeout_ms`.

Odpověď: A

---

## Kolo 17 – nejasnosti z testů obnovy certifikátu (2026-11-16)

Tester našel místa, která `spec/12` nechává otevřená. Upřesnění bez
nového chování (R90 jen pro novou obnovu, `request_id` bez unique, formát
výstupu, `problem_detail` u PKCS#12 bez klíče) doplní architekt přímo do
spec. Rozhodnutí o chování:

**Q67 – `ack-download` vrátí 400 nebo 401.** Nástupce je v té chvíli už
uložený a pokladny přepnuté (R96). Doslovné čtení R101 dává `Failed`, takže
by certifikát ztratil nástupce (`successor()` počítá jen `Acknowledging`
a `Completed`) a mohl se obnovovat znovu.
- a) Konečný problém v `Acknowledging` → `Completed` s
  `acknowledged_at = null` a vyplněným `problem` (`RequestFailed`)
  a `problem_detail`; `CertificateRenewalFailed` se nevyvolá. Nástupce zůstává
  platný. ★
- b) `Failed` podle doslovného R101 (nástupce zůstane uložený, ale nebude
  nástupcem).

Odpověď: A (2026-11-16)

**Q68 – Exit kód `eet:certificate:renew` v okrajových případech.**
- a) Obsazený zámek („běží jinde“) a `--dry-run` → kód 0 (nic neselhalo);
  neočekávaná výjimka u jednoho certifikátu se vypíše (bez citlivých
  údajů), ostatní certifikáty se zpracují a příkaz skončí kódem 1. ★
- b) Obsazený zámek → kód 1 (monitoring ho uvidí).

Odpověď: A (2026-11-16)

---

## Kolo 18 – po implementaci obnovy certifikátu (2026-11-17)

**Q69 – Obnova v `Acknowledging`, když klíč starého certifikátu nejde
dešifrovat** (např. po změně `APP_KEY`). Nástupce je uložený a pokladny
přepnuté. Ack ale nejde podepsat. R97 řeší jen vypršení starého certifikátu,
R98 se na `Acknowledging` nevztahuje. Implementer zatím nechal obnovu
v `Acknowledging` s dočasným problémem `TemporaryError`
(`certificate_unusable`) do vypršení starého certifikátu. `eet:status` to
ale nehlásí (R106 hlásí jen `Failed` a `UnknownPendingRequest`).
- a) Stejně jako u vypršení: ack se nepošle a obnova přejde do `Completed`
  s `acknowledged_at = null` a `problem = CertificateUnusable`. Nástupce
  zůstává a CA data stejně smaže po 30 dnech. ★
- b) Ponechat chování implementace (dočasný problém do vypršení starého
  certifikátu).

Odpověď: A (2026-11-17)

---

## Kolo 19 – po revizi obnovy certifikátu (reviewer + security, 2026-11-17)

`composer test` 901/901. Reviewer: nic blokujícího, chyba F1 + upřesnění.
Security: jeden vysoký a jeden střední nález, zbytek zpevnění.

**Q70 – (security, vysoký) HTTP eventy prozradí PKCS#12 a heslo.**
`Http::withoutGlobalConfiguration()` vypne jen globální middleware, ale
Laravel dál vyvolává eventy `RequestSending` (s JWT) a `ResponseReceived`
(s celou odpovědí `claim-download`, tj. base64 PKCS#12 a heslem). Telescope
nebo jiný logger hostitele by je uložil, což porušuje R103. U odesílání tržeb
jsou eventy záměrně povolené (R66, Q43), protože v nich nic tajného není.
- a) Volání CA EET API se posílají **bez HTTP eventů**; `Http::fake()`
  (stuby, záznam, `preventStrayRequests`) dál platí. Test: listener na
  `ResponseReceived`/`RequestSending` nic z volání CA neuvidí. ★
- b) Eventy ponechat jen pro volání bez tajných dat (vše kromě
  `claim-download`).

Odpověď: A (2026-11-17)

**Q71 – (security, střední) Kontrola vydavatele nástupce.** R95 kontroluje
CN, `validTo` a shodu s metadaty ze **stejné** odpovědi. Podvržená odpověď
(kompromitovaný endpoint, zachycené TLS) by mohla podstrčit self-signed
certifikát se správným CN a R96 by na něj přepnul pokladny.
- a) Nástupce musí navíc mít produkční politiku (`…10.1.…`), stejný DN
  vydavatele a stejný identifikátor klíče autority (AKI) jako obnovovaný
  certifikát. Pokud je ve uložené certifikační cestě obnovovaného
  certifikátu certifikát vydavatele, musí podpis nástupce ověřit. Jinak
  `CertificateMismatch`. ★
- b) Jen produkční politika a DN vydavatele.
- c) Nic navíc (spolehnout se na TLS).

Odpověď: A (2026-11-17)

**Q72 – Zpevnění z revize (security, nízké).**
- a) Vše dle návrhu: ★
  1. TTL zámku R104 = `max_wait_seconds` + 5 × `renewal.timeout_ms` + 60 s
     a přechody stavu obnovy se zapisují jen ze stavu, ze kterého krok
     vycházel (souběžný zápis neprepíše `Acknowledging` na `Failed`);
  2. příkaz u neočekávané výjimky vypíše zprávu jen u výjimek balíčku,
     u ostatních (např. `QueryException` s bindingy) jen třídu;
  3. `problem_detail` se před uložením zbaví řídicích znaků (C0, C1, DEL);
  4. `reqId` v odpovědi `status` se musí shodovat s `request_id` obnovy,
     jinak `TemporaryError`;
  5. eventy `CertificateRenewed` a `CertificateRenewalFailed` používají
     `SerializesModels`.
- b) Jen body: ___

Odpověď: A (2026-11-17)

**Q73 – Upřesnění z revize (reviewer).**
- a) Vše dle návrhu: ★
  1. (F1, chyba) přechod do `Completed` po vypršení starého certifikátu
     vynuluje `problem` a `problem_detail` (předchozí dočasný problém
     nezůstane viset); výjimkou je jen `CertificateUnusable` (Q69)
     a `RequestFailed` (Q67);
  2. R93 doplnit chování implementace: `reqId` z `not-finished`, který patří
     ne-`Failed` obnově téhož certifikátu, se ignoruje; převzetí `reqId`
     z dřívější `Failed` obnovy má přednost před neznámými `reqId` ve stejné
     odpovědi;
  3. R101: **jakýkoli** HTTP status mimo dokumentovaný úspěch (renew 201,
     ack 204, ostatní 200) a mimo 400/401/404/409 je `TemporaryError`;
  4. `--dry-run` vyhodnotí R90 a certifikát, který obnovit nejde, vypíše
     jako „nelze obnovit“ (kód 1 stejně jako ostrý běh); `--certificate`
     s `--taxpayer` vypíše u certifikátu jiného poplatníka „nepatří
     zadanému poplatníkovi“ (kód 1);
  5. test na import `.p12` bez klíče (`MissingPrivateKey` místo dřívějšího
     `Unreadable`) a řádek do CHANGELOG (zapíše člověk).

Odpověď: A (2026-11-17)

---

## Kolo 20 – po kontrolní revizi obnovy (reviewer + security, 2026-11-17)

`composer test` 930/930, lokálně i s nejnižšími závislostmi (Laravel 12.71,
Testbench 10.2, Pest 4.6; PHP 8.5). Opravy bez nového rozhodnutí (spadají pod
R94, R96, R104): ošetření selhání commitu ruční transakce, přetečení
obřího `pollAfterSeconds`, souběžný insert nástupce (unique) → krok se
zahodí, přesnější hledání OID politiky, doplnění testů (TTL zámku,
souběh v kroku stažení, text u `--taxpayer`, hlídání privátních vlastností
`PendingRequest`).

**Q74 – Nástupce, když v uložené cestě chybí vydavatel.** Q71 ověřuje
podpis nástupce jen tehdy, když uložená certifikační cesta obnovovaného
certifikátu obsahuje jeho vydavatele. Jinak zbývají jen DN vydavatele, AKI
a OID politiky, a ty jde zkopírovat. Podvržená odpověď by tak prošla
a pokladny by se přepnuly na nepoužitelný certifikát (tržby by EET
odmítal; klíč by ale nebyl kompromitován). PKCS#12 z DIS+ cestu obsahuje.
U PEM importu bez cesty chybí.
- a) Fail closed: když v uložené cestě není certifikát se subjektem rovným
  DN vydavatele obnovovaného certifikátu, je to `CertificateMismatch`
  (a `eet:status` to nahlásí). Certifikát vydavatele se hledá podle DN
  a ověřuje se podpisem, ne jen podle SKI/AKI. README: importovat
  s certifikační cestou. ★
- b) Ponechat Q71: bez vydavatele v cestě se podpis neověřuje.
- c) Přibalit a připnout certifikáty CA EET (EETv2 NCA SubCA RSA) jako
  kotvu důvěry; zdroj certifikátů by ale musel povolit člověk (B2).

Odpověď: A (2026-11-17)

**Q75 – (security, nízké, follow-up) Šifrovaný klíč v `QueryException`.**
Když uložení certifikátu selže jinou chybou DB než duplicitou, Laravel vloží
do zprávy `QueryException` SQL s bindingy, tedy i PEM a **zašifrovaný**
`private_key`. Výjimka z `Eet::importCertificate()` i
`Eet::renewCertificate()` tak doputuje do logu hostitele. Na `main` se
`ImportCertificate` chová stejně, takže nejde o regresi. Doslova to R15
neporušuje (nejde o čistý klíč), ale log spolu s uniklým `APP_KEY` dává
klíč v otevřené podobě.
- a) R15 platí i pro šifrovaný klíč: v obou místech zápisu certifikátu se
  `QueryException` znovu vyhodí bez bindingů (stejné spojení a SQL,
  původní výjimka jako `previous`). Veřejný kontrakt se nemění. Udělat
  v tomto PR. ★
- b) Totéž, ale jako samostatné GitHub issue po mergi.
- c) Ponechat; šifrovaný text R15 nepokrývá.

Odpověď: A (2026-11-17). Upřesnění architekta: jako `previous` se předá výjimka ovladače (PDO), ne původní `QueryException`, protože Laravel skládá zprávu z `previous` a bindingy by se vrátily.

Follow-up po závěrečné revizi (security, nízké, není regrese; navrženo jako
GitHub issue): na PostgreSQL přidá PDO u porušení NOT NULL / CHECK (SQLSTATE
23502, 23514) do zprávy `DETAIL: Failing row contains (…)` se všemi
hodnotami řádku včetně PEM a šifrovaného klíče. Vlastní schéma balíčku to
nevyvolá, nastane to jen po úpravě schématu hostitelem. Návrh: `QueryErrors`
u SQLSTATE třídy 23 nahradí výjimku ovladače očištěnou `PDOException`
(jen SQLSTATE a první řádek zprávy).

## Kolo 21 – odstranění stropu PHPStanu (issue #3, dříve #6 v původním repu, 2026-11-17)

**Q76 – Strop `phpstan/phpstan <2.3.6` nejde odstranit pro linie s Pest 4.**
Plugin `pestphp/pest-plugin-type-coverage` opravil nekompatibilitu
s PHPStan 2.3.6 (Q47) jen v řadě 5.x (v5.1.1). Nejnovější 4.x (v4.0.4) dál
padá na `AnalyserResult::getCollectedData()`. Ověřeno lokálně bez stropu:
Laravel 12 / Testbench 10 prefer-stable (Pest 4.7.8, plugin 4.0.4,
PHPStan 2.3.6) → type coverage padá; prefer-lowest (PHPStan 2.1.32) a Pest 5
(plugin 5.1.1, PHPStan 2.3.6) projdou. Podmínku „PHPStan <2.3.6 jen
s pluginem 4.x“ `composer.json` vyjádřit neumí. `composer.json` mění jen
člověk, workflow devops.
- a) Strop v `composer.json` ponechat a issue #3 nechat otevřené, dokud
  plugin nevydá opravu i v řadě 4.x (nebo dokud matice nepřestane
  podporovat Pest 4). Nic se nemění. ★
- b) Strop z `composer.json` odstranit a v `tests.yml` u linií s Pest 4
  přidat `composer require "phpstan/phpstan:<2.3.6" --no-update` (devops).
  Pest 5 linie dostanou aktuální PHPStan; workflow nese výjimku navíc.
- c) Zvednout spodní hranici pluginu na `^5.1.1`, tedy fakticky ukončit
  podporu Pest 4 (mění podporovanou matici v `spec/05-infrastructure.md`,
  breaking pro vývoj, ne pro hostitele).

Odpověď: A (2026-11-17)

Doplnění k Q64 (2026-11-17): PR #9 v původním repu (obnova certifikátu) člověk mergnul bez
běhu CI matice (odchylka → b pro tento PR). PHP 8.3 a Windows zůstávají
neověřené do příštího běhu CI.

## Kolo 22 – issues #6, #7, #8 (2026-11-30)

Balíček je vydaný (v1.0.1). Všechno níže je zpětně kompatibilní (minor
verze 1.1.0) s výjimkou Q77 a), která mění chování `resubmit()`.

**Q77 – (#6) Jak `resubmit()` ohlásí obsazený zámek.** Dnes vrátí tržbu
beze změny (R45), stejně jako u tržby, kterou není co odeslat. Hostitel
to nerozliší.
- a) Nová doménová výjimka `SaleLocked` (`Exceptions\SaleLocked`, nese
  `int $saleId`), kterou `Eet::resubmit()` / `ResubmitSale::handle()`
  vyhodí, když zámek R43 nejde získat. Nic se nezmění (žádné
  znovuotevření, pokus ani job). „Vráceno beze změny“ pak znamená jen
  „nic k odeslání“. `eet:resubmit --sale` výjimku zachytí a tržbu vypíše
  jako přeskočenou (exit kód beze změny). Bez souběhu, odpovídá pravidlu
  „explicitní výsledek“ v AGENTS.md. **BREAKING** chování → vydání 2.0.0. ★
- b) Veřejný dotaz `Sale::isLocked(): bool` (zámek je teď obsazený),
  `resubmit()` beze změny. Zpětně kompatibilní (1.1.0), ale se souběhem:
  mezi dotazem a voláním může zámek získat job a `resubmit()` pak dál
  tiše vrátí tržbu.
- c) Obojí: `isLocked()` pro zobrazení v seznamu a `SaleLocked`
  z `resubmit()` (BREAKING, 2.0.0).

Odpověď: C (2026-11-30)

**Q78 – (#7) Veřejný dotaz na znovuotevření.** Návrh: `Sale::isReopenable():
bool` je `true`, právě když je tržba `Rejected` a odmítající pokus má výsledek
`AmbiguousError` nebo `Rejected` s kódem 4 (R64). Pro jakýkoli jiný stav
vrací `false`. `resubmit()` bez `force` a výpis `eet:status` (R54) se řídí
touto metodou.
- a) `isReopenable()` a navíc relace `Sale::rejectingAttempt(): BelongsTo`
  (přes existující `rejecting_attempt_id`, aby hostitel ukázal kód
  a text odmítnutí). ★
- b) Jen `isReopenable()`.

Odpověď: A (2026-11-30)

**Q79 – (#8) Jak dotazovat lhůtu 48 h v databázi.** `occurred_at` je
řetězec ve formátu EET s posunem (`…+01:00` / `…+02:00`). Porovnání
řetězců v SQL se kolem změny letního času spletě až o hodinu a nejde
přenositelně převést na MySQL, PostgreSQL i SQLite.
- a) Nový sloupec `eet_sales.deadline_at` (datetime, index) = `occurredAt`
  + 48 h, uložený v časové zóně aplikace jako ostatní časová razítka.
  Vyplní se při založení tržby (i storna). Nová migrace sloupec přidá
  a u existujících tržeb ho dopočítá. Scopes i `isOverdue()` ho
  používají. Hostitel musí znovu publikovat migrace (README, CHANGELOG). ★
- b) Scopes porovnávají řetězce a tolerují chybu až 1 h kolem změny času.
- c) Žádné scopes, jen metody instance (issue #8 by zůstal napůl).

Odpověď: A (2026-11-30)

**Q80 – (#8) Hranice a překryv upozornění s `SaleOverdue`.** Platí
`N = overdue.warn_before_hours`. Návrh: tržba je „před lhůtou“, když splňuje
podmínky `isOverdue()` kromě času (ostrý mód, produkce, `Unconfirmed` nebo
uvízlá) a platí `deadline_at − N h < now() ≤ deadline_at`. Tím se zrcadlí
ostrá nerovnost u R44 a obě skupiny jsou disjunktní.
- a) `SaleDeadlineApproaching` se vyvolá jen pro tržbu, která je „před
  lhůtou“. Když se tržba poprvé zkontroluje až po lhůtě, vyvolá se jen
  `SaleOverdue` (upozornění se nedožene). Scope
  `deadlineWithin(int $hours)` vrací jen tržby „před lhůtou“ pro N =
  `$hours` (bez propadlých), scope `overdue()` jen propadlé. Seznam „Dohled
  EET“ sloučí obě skupiny. ★
- b) Jako a), ale po lhůtě se vyvolají obě události (nejdřív upozornění)
  a `deadlineWithin()` zahrnuje i propadlé tržby.

Odpověď: A (2026-11-30)

**Q81 – (#8) Platné hodnoty `overdue.warn_before_hours`.** Výchozí `null`
(vypnuto).
- a) `null` nebo int 1–47. Jinak `InvalidConfiguration` (R68).
  `deadlineWithin(int $hours)` přijme 1–47, jinak vyhodí
  `\InvalidArgumentException`. ★
- b) `null` nebo int ≥ 1 bez horní hranice (≥ 48 by upozornil hned po
  založení tržby).

Odpověď: A (2026-11-30)

**Q82 – (#8) Má `eet:status` vypisovat tržby „před lhůtou“?** Issue chce
jen vyvolání události v `eet:status` (jako u R44).
- a) Ne. `eet:status` jen vyvolá `SaleDeadlineApproaching` (je-li
  zapnuté), výpis a exit kód se nemění. Seznam si hostitel udělá přes
  scope. ★
- b) Ano, vypsat je (při zapnutém `warn_before_hours`), exit kód beze změny.
- c) Ano, vypsat je a exit kód 1.

Odpověď: A (2026-11-30)

Upřesnění architekta po testerovi (2026-11-30, bez nového rozhodnutí,
plyne z R109/R44): `deadline_at` se vždy počítá z ukládaného `occurred_at`
(i při přepsání ve factory); nová migrace je vratná jako ostatní;
`deadline_warned_at = now()` stejně jako `overdue_notified_at`.

### Kolo 22 – po revizi (reviewer + security, 2026-11-30)

Opravy bez nového rozhodnutí (spadají pod R107, R110, R111): `isLocked()`
na Laravelu 12.71 (memcached hlásí volný zámek jako obsazený, database
nebere ohled na vypršení), přesnost `now()` v `isOverdue()` vs. scopes
(sekundy), čerstvý stav tržby před `SaleOverdue` po `SaleLocked`, zbytečné
UPDATE v `eet:status`.

**Q83 – Migrace `deadline_at` při upgradu v produkci.** Na MySQL běží
přidání sloupce, dopočet a `NOT NULL` jako samostatné kroky. Stará verze
kódu, která během nasazení dál eviduje tržby, vloží `deadline_at = NULL`
a krok `NOT NULL` selže (migrace zůstane napůl). Po něm zase stará verze
neumí tržbu vložit. Na PostgreSQL drží celá migrace v jedné transakci
exkluzivní zámek `eet_sales` po celý dopočet. Při milionech tržeb a
dotazu po řádcích to zastaví evidenci na desítky minut.
- a) Ponechat `NOT NULL` (R109 beze změny). Dopočet po dávkách (jeden
  dotaz na dávku), těsně před `NOT NULL` se dopočet zopakuje, migrace
  běží mimo transakci a jde bezpečně spustit znovu. README a CHANGELOG:
  migraci spustit v režimu údržby (`php artisan down`) spolu s nasazením
  kódu 2.0.0. ★
- b) Sloupec zůstane `null`ovatelný. Nová verze ho vyplní vždy, ale tržby
  vložené starou verzí během nasazení zůstanou `null` a scopes/upozornění
  je neuvidí, dokud je nedopočítá další spuštění migrace. Změna R109.

Odpověď: balíček zatím nepoužívají produkční aplikace, tedy udělat to co nejjednodušeji. (2026-11-30)
Upřesnění architekta: migrace zůstává, jak je (`NOT NULL`, dopočet čte po 500 řádcích a zapisuje po řádku, R109 beze změny); README jen doporučí spustit ji spolu s nasazením kódu 2.0.0.

**Q84 – (security, nízké, není regrese) Výjimka z listeneru hostitele
zastaví naplánování dalšího pokusu.** Eventy (nově i
`SaleDeadlineApproaching`) se vyvolávají synchronně před naplánováním
jobu R40. Když listener hostitele vyhodí výjimku, další `ResubmitSale` se
nenaplánuje a tržbu zachrání až `eet:resubmit` z cronu. Totéž platí pro
všechny existující eventy.
- a) Samostatné GitHub issue po mergi (týká se všech eventů, ne jen
  #8). ★
- b) Opravit v tomto PR.

Odpověď: A (2026-11-30)

## Kolo 23 – issue #10: výjimka z listeneru hostitele (2026-12-03)

Navazuje na Q84 → A. Eventy R39, R44 a R110 se vyvolávají synchronně po
commitu, ale před naplánováním jobu R40 (`ResubmitSale`, `ResubmitUnconfirmedSale`,
`register()`). Když listener hostitele vyhodí výjimku, job se nenaplánuje
a tržbu zachrání až `eet:resubmit` z cronu. `register()` navíc vyhodí
výjimku, i když je tržba uložená a pokus proběhl.

**Q85 – Jak se má balíček zachovat, když listener hostitele vyhodí výjimku?**
- a) Job R40 se naplánuje vždy (i když listener vyhodil výjimku), výjimka
  se pak předá volajícímu beze změny. Chování Laravelu zůstane (výjimka
  z listeneru není skrytá). `register()` může dál vyhodit výjimku u uložené
  tržby; opakované volání se stejnými daty vrátí uloženou tržbu (R26).
  Eventy za tím, který selhal, se v tomto pokusu nevyvolají. ★
- b) Výjimky z listenerů balíček zachytí, předá do `report()` a pokračuje
  (vyvolá i další eventy, naplánuje job, `register()` vrátí tržbu).
  Hostitel výjimku uvidí jen v logu, volající se o ní nedozví.
- c) Naplánovat job před vyvoláním eventů. Mění pořadí v R40; s frontou
  `sync` (testy) by se další pokus provedl dřív, než listener uvidí
  `SaleUnconfirmed`.

Odpověď: A (2026-12-03)

**Q86 – Výjimka z listeneru eventu vyvolaného před pokusem.** Q85 řeší
eventy po pokusu. Dva eventy se ale vyvolávají před ním:
`SalePreflightWarned` v `register()`/`reverse()` (tržba je uložená jako
`Pending`) a `SaleReopened` v `resubmit()` (tržba je už `Unconfirmed`).
Dnes výjimka z listeneru zastaví operaci: pokus neproběhne, job se
nenaplánuje. `Pending` tržbu po 68 s (R63) a znovuotevřenou `Unconfirmed`
tržbu pak odešle až `eet:resubmit` z cronu.
- a) Ponechat: výjimka se předá hned, bez pokusu a bez jobu. Tržba je
  uložená a `eet:resubmit` ji odešle (`Pending` jako uvízlou). Pravidlo to
  jen popíše. ★
- b) Pokus i job proběhnou i tak a výjimka se předá až na konci. Eventy
  po pokusu se ale podle Q85 → A nevyvolají (např. `SaleConfirmed` se
  ztratí úplně, protože přechod nastane jen jednou).
- c) Přesunout `SalePreflightWarned` z `register()`/`reverse()` za pokus
  (mění pořadí eventů); `SaleReopened` jako a).

Odpověď: C (2026-12-03)

### Kolo 23 – revize Q84–Q86 (reviewer, 2026-12-03)

Bez nového rozhodnutí (pravidlo to jen výslovně uvede): pevné pořadí
commit → eventy (přechodový event, `SalePreflightWarned` při
`CertificateEicMismatch`, `SaleOverdue` | `SaleDeadlineApproaching`) →
uvolnění zámku → job → předání první výjimky beze změny. Listenery běží se
zámkem R43. Podle Q85 → A se `SaleOverdue` a `SaleDeadlineApproaching` za
selhaným eventem jen odloží (razítko se nenastaví, další kontrola je
dožene), kdežto přechodový event a `SalePreflightWarned` z pokusu se
ztratí natrvalo.

**Q87 – Revize Q86: platí A, nebo C?** Reviewer upozornil, že Q86 → A
odporuje R62 („Lokální varování nikdy nezastaví odeslání“). Rozbitý
listener `SalePreflightWarned` by zastavil odeslání každé tržby
s varováním (`UnusualRegistrationUnitNumber` platí pro všechny tržby
jednotky). Tržba zůstane `Pending` bez pokusu i jobu a zachrání ji jen
cron `eet:resubmit`, který balíček jen doporučuje. Bez cronu propadne
lhůta 48 h.
- a) Ponechat Q86 → A a R62 doplnit o výjimku pro listener.
- c) Q86 → C: `SalePreflightWarned` z `register()`/`reverse()` se vyvolá
  až po pokusu, spolu s ostatními eventy pokusu. `SaleReopened` zůstane
  podle A. ★

Odpověď: C, opraveno (2026-12-03)

**Q88 – Výjimka z listeneru uvnitř jobu `ResubmitSale`.** Podle Q85 → A
job naplánuje další `ResubmitSale` a pak spadne na výjimce. Při
`tries > 1` (Horizon, `--tries=3`) ho worker hned zopakuje bez backoffu.
Proběhne tak pokus mimo backoff a vznikne druhý řetěz jobů, který poběží,
dokud tržba není potvrzená. R43 brání jen souběhu, ne dvěma řetězům.
- a) Job výjimku předá do `report()` a skončí úspěšně. Další job je už
  naplánovaný. ★
- b) Job výjimku vyhodí (chování Laravelu) a README upozorní na
  `tries = 1`.
- c) Job dostane `$tries = 1` (změna kontraktu §8, `queue:retry` by
  řetěz zdvojil i tak).

Odpověď: A (2026-12-03)

**Q89 – Výjimka z listeneru v `eet:resubmit` a `eet:status`.** Volání
`NotifyOverdueSale` po pokusu leží v `eet:resubmit` mimo `try/catch`.
Výjimka z listeneru `SaleOverdue`/`SaleDeadlineApproaching` proto ukončí
celý příkaz a další tržby se nezpracují, což odporuje R53. V `eet:status`
výjimka přeruší smyčku dřív, než se vypíše výčet R54.
- a) V obou příkazech je to neočekávaná výjimka podle R53. Příkaz ji
  předá do `report()`, vypíše chybu u tržby, pokračuje dalšími tržbami
  a skončí s exit kódem 1. ★
- b) `eet:resubmit` podle a). `eet:status` výjimku jen zapíše do
  `report()`, výpis dokončí a exit kód nezmění.

Odpověď: A (2026-12-03)

**Q90 – Slib v README „The result is never an exception“.** Podle Q85 →
A může `register()` (i `reverse()`, `resubmit()`) vyhodit výjimku
z listeneru až po uložení a odeslání tržby. Hostitel, který ji vyloží
jako „tržba nevznikla“ a zaeviduje ji znovu s dalším pořadovým číslem,
vytvoří v EET dvě tržby za jeden prodej. Laravel se navíc zastaví na
prvním listeneru, který vyhodí, takže další listenery téhož eventu ho
nedostanou.
- a) README a Boost skill uvedou: výjimka, která není doménovou výjimkou
  balíčku, může přijít po uložení tržby, opakovat je třeba se stejnými
  daty (R26). Pro maily a podobné vedlejší efekty doporučí listenery
  `ShouldQueue`. ★
- b) Jen opravit větu v README, bez doporučení.

Odpověď: A (2026-12-03)

### Kolo 23 – revize specifikace R113 (reviewer, 2026-12-03)

Opravy bez nového rozhodnutí: odkazy na výjimku R113 v R53, R54, R64,
R110 a v §1 kontraktu; job po konečném výsledku se chová stejně jako po
opakovatelném (Q88 → A); výjimka z listeneru zastaví i další listenery
téhož eventu (dispatcher Laravelu); doplněná a zpřesněná akceptační
kritéria (`reverse()`, sloučený `SalePreflightWarned`, `eet:resubmit`
s potvrzením, `SaleReopened` v příkazu, ostatní výjimky jobu).

**Q91 – Naplánování jobu selže po výjimce z listeneru.** Podle R113 se
po výjimce z listeneru ještě naplánuje job. Když selže i to (např.
nedostupný Redis při `dispatch`), jsou dvě výjimky a předat jde jen
jednu.
- a) Předá se výjimka z naplánování (job chybí, to je vážnější).
  Výjimka z listeneru se předá do `report()`. ★
- b) Předá se výjimka z listeneru (podle R113 „beze změny“), výjimka
  z naplánování se předá do `report()`.

Odpověď: A (2026-12-03)

**Q92 – Je změna z issue #10 BREAKING?** Rozhraní eventů se nemění, ale
hostitel pozná: `SalePreflightWarned` přijde až po přechodovém eventu
a tržba v něm už není `Pending`; při varování z validace
a `CertificateEicMismatch` přijde jeden event místo dvou; výjimka
z listeneru už nezastaví odeslání; selhání listeneru v jobu se neobjeví
ve `failed_jobs`; `eet:status` může nově skončit kódem `1`. Q77 označil
srovnatelnou změnu chování (R45) jako BREAKING.
- a) BREAKING, vydat jako 3.0.0.
- b) Není BREAKING (oprava chyby), vydat jako 2.1.0; v changelogu
  změny vyjmenovat v sekci „Changed“. ★

Odpověď: B (2026-12-03)

### Kolo 23 – po revizi implementace (reviewer + security, 2026-12-03)

Opravy bez nového rozhodnutí: README a Boost skill nesmí slibovat, že po
výjimce je tržba vždy odeslaná a job naplánovaný (neplatí u
`SaleReopened`, obsazeného zámku a konečného výsledku); test „ostatní
výjimky job vyhodí“ musí výjimku vyvolat v pokusu, ne už v
`forSending()`.

**Q93 – Výjimka z kontroly R44/R110 po pokusu, která nepochází
z listeneru.** Implementace bere celou kontrolu lhůty po pokusu (i její
podmíněný UPDATE razítka) jako součást eventů pokusu. Chyba databáze
v tom UPDATE se tak chová jako výjimka z listeneru: job ji nahlásí
a skončí úspěšně, ačkoli R113 říká, že ostatní výjimky job vyhodí.
`eet:status` stejně tak nahlásí a přeskočí jakoukoli výjimku z kontroly
lhůty (exit kód 1 jako dosud). Kdyby job takovou výjimku vyhodil, je
další job už naplánovaný a worker s `tries > 1` by založil druhý řetěz
(problém Q88).
- a) Kontrola R44/R110 po pokusu je součást eventů pokusu; jakákoli její
  výjimka se chová jako výjimka z listeneru. V `eet:status` je jakákoli
  výjimka z kontroly lhůty neočekávaná výjimka podle R53 (`report()`,
  pokračovat, exit 1). R113 a §9 se tak doplní, kód zůstane. ★
- b) Rozlišit přesně: jen výjimka z listeneru; chyba UPDATE se z jobu
  i z `eet:status` vyhodí (kód se změní, v jobu hrozí druhý řetěz).

Odpověď: A (2026-12-03)

**Q94 – Listenery běží pod zámkem R43, ale TTL s nimi nepočítá.**
(security, nízké) TTL je `response_timeout_ms` + 30 s. Pomalý synchronní
listener (SMTP, webhook) může zámek přetáhnout; souběžný job nebo
`eet:resubmit` pak pošle další pokus a vzniknou dva řetězy jobů. Tržba se
neztratí, EET opakované zaslání povoluje. README už doporučuje
`ShouldQueue` listenery.
- a) Ponechat a v README výslovně uvést, že synchronní listener tržby
  běží pod zámkem s omezeným TTL. ★
- b) Samostatné issue: eventy vyvolat až po uvolnění zámku (změna R113
  a R40).

Odpověď: A (2026-12-03)

**Q95 – Každý běh `eet:resubmit` bez `--sale` přidá další řetěz jobů.**
(security, nízké, existuje už před touto změnou) `scheduleAfter()`
nehlídá, jestli už nějaký job pro tržbu čeká. Doporučený cron
`eet:resubmit` tak při dlouhém výpadku EET přidá při každém běhu jeden
řetěz; totéž `queue:retry` nad jobem ve `failed_jobs`.
- a) Samostatné GitHub issue po mergi. ★
- b) Řešit v tomto PR.

Odpověď: A (2026-12-03)

### Kolo 23 – druhé kolo revize implementace (reviewer + security, 2026-12-03)

Opravy bez nového rozhodnutí: text chybového řádku R53 zapsán do
specifikace (kód ho používá od R53), kritéria ho ověřují přesně; varianta
s frontou `sync` pro `resubmit()`; README nesmí u pořadí eventů slibovat
naplánování jobu; hlavička a §1 kontraktu doplněny o R113, Q91 a Q93.

**Q96 – Selhání samotného `report()`.** (security, nízké, nejisté)
`report()` v Laravelu vyhodí výjimku, když selže logger (plný disk),
callback `reportable()` nebo metoda `report()` výjimky hostitele. V jobu
je tou dobou další job už naplánovaný; job pak skončí výjimkou a worker
s `tries > 1` ho zopakuje, takže vznikne druhý řetěz (jako Q88). Ve
scheduleru by výjimka z `report()` nahradila výjimku z naplánování (Q91)
a v `eet:status` by ukončila příkaz. Tržba se neztratí ani nezdvojí,
jen přibudou opakovaná zaslání omezená `tries`.
- a) Neřešit v tomto PR; přidat do issue k Q95 (řetězy jobů). ★
- b) Obalit `report()` v jobu, scheduleru a příkazech do `try/catch`,
  který chybu reportování spolkne.

Odpověď: kompletně out of scope, jelikož je to velmi nepravděpodobné (2026-12-03)

## Kolo 24 – issues #14–#19 z hostitelské aplikace (2026-12-05)

Architekt ověřil každé issue proti kódu, specifikaci a dokumentaci MF ČR
(Popis rozhraní v1.2, PG/PROD, CA). Shrnutí:

| Issue | Ověření | Doménově |
|---|---|---|
| #14 výběr certifikátu podle prostředí | Chování popsané v issue je pravdivé, ale **vědomé** (R60, Q24). Nově: test „OID `…10.1.` = produkce“ je spolehlivý (už ho používá obnova R90) a rozhodne oba směry. Škoda je reálná: produkční tržba podepsaná playground certifikátem skončí nejspíš kódem 4 → `Rejected`. Znovuotevření (R64) vybere znovu tentýž certifikát, takže tržba neodejde, dokud hostitel certifikát nesmaže. | oprávněné, změna Q24 |
| #15 signál „volání neprovedlo pokus“ | Pravda. R45/R107 berou zámek před kontrolou stavu a tržbu `Confirmed`/`Verified`/čerstvou `Pending` vrátí beze změny a bez signálu. U `register()` (R26) totéž. | oprávněné (UX/audit hostitele, EET se netýká) |
| #16 dohledání tržby napříč prostředími | Chování je vědomé (R26, Q10) a **doménově správné**: POK z playgroundu není platný a povinnost evidence nesplňuje (R 2.2.2). Tržbu z playgroundu je po přepnutí do produkce naopak nutné odeslat znovu. Opačný směr (produkce → playground) je vývojářský scénář. Tržbu podle identity hostitel najde přes veřejný model `Sale` (sloupce jsou kontrakt, 10-interface §6). Pozn.: issue používá „DIČ“ a „provozovna“, v EET 2.0 jde o EIČ a evidenční jednotku. | neoprávněné jako chyba |
| #17 `Create*` bez savepointu | Pravda (PostgreSQL po chybě zruší celou transakci). Týká se i `ImportCertificate` (R13): po souběžném importu se existující záznam dohledává ve zrušené transakci, takže místo něj vyletí `QueryException`. | oprávněné, chyba |
| #18 stažení neodeslané tržby | Pravda: tržbu se snímkem (R23), ke které nikdy nebude certifikát, nejde zastavit a založení nové hrozí dvojí evidencí. Doménově v pořádku, pokud ze tržby **prokazatelně** nic neodešlo; poplatník pak musí tržbu zaevidovat znovu (povinnost trvá i po 48 h, P 6). | oprávněné, nová funkce |
| #19 `sanitize()` maže diakritiku | **Neplatí.** R 3.1, 3.4.2.6 a 3.5.2.4: texty chyb a varování jsou jen ASCII 9, 10, 13, 32–126, „textový popis chyby nepoužívá diakritiku“, max. 100 znaků; seznam chyb (3.5.4) to opakuje. Příklady z issue („Neplatný podpis SOAP zprávy“) ve skutečnosti zní „Neplatny podpis SOAP zpravy“. `substr()` nad ASCII nic nerozřízne. | neoprávněné |

**Q97 – #19 diakritika v textech EET.**
- a) Zavřít jako neplatné s odkazem na R 3.1/3.4.2.6/3.5.2.4; R65 beze změny. ★
- b) Přesto zachovávat písmena UTF-8 (`\p{L}` …, `mb_substr`) pro případ, že EET dokumentaci poruší.

Odpověď: A

**Q98 – #16 tržba napříč prostředími.**
- a) Zavřít jako chování podle R26/Q10; do README (implementer) přidat
  ukázku, jak najít tržbu podle identity přes `Sale::query()` bez ohledu na
  prostředí. README zároveň doporučí: před ostrým provozem ověřit spojení
  v produkci přes `eet:verify` / `Eet::verifyConnection()` (ověřovací mód,
  nic se neukládá ani neeviduje, R47, R55) a po přepnutí do produkce
  nevolat znovu `register()` pro tržby, které vznikly v playgroundu (po
  `changeEnvironment()` se samy znovu neodešlou, R23, R59; nové volání by
  ale založilo závaznou tržbu v produkci). Specifikace se nemění. ★
- b) Nová metoda `Eet::findSale(CashRegister, SaleData): ?Sale` napříč
  prostředími.
- c) `register()` vyhodí výjimku, když tržba existuje v jiném prostředí
  (rozporuje R26/Q10 a zablokuje legitimní přechod playground → produkce).

Odpověď: A

**Q99 – #17 test savepointu.** Nové pravidlo R114: `createTaxpayer`,
`createRegistrationUnit`, `createCashRegister` a `importCertificate`
uvnitř transakce hostitele vrátí po porušení unikátního indexu jen vlastní
savepoint; transakce hostitele zůstane použitelná (`Duplicate*` resp.
existující certifikát podle R13). CI má jen SQLite, které transakci po
chybě nezruší, takže samotnou chybu PostgreSQL test nezopakuje.
- a) Testovat na SQLite: souběžný duplikát (vložený těsně před insertem)
  uvnitř `DB::transaction()` hostitele → `Duplicate*`, úroveň transakce se
  nezmění, savepoint se otevřel a vrátil (eventy transakce). ★
- b) Přidat do CI lane s PostgreSQL (devops, změna `spec/05`, služba
  v workflow).

Odpověď: A

**Q100 – #14 prostředí certifikátu (mění Q24/R60).** Rozhoduje jen
`hasProductionPolicy()` (OID `1.2.203.19122063.10.1.…`), playground OID
není potřeba znát.
- a) Kandidátem pro podpis (R16, i připnutý certifikát) je jen certifikát,
  jehož politika odpovídá prostředí **tržby** (produkční politika ⇔
  `production`). Když žádný nezbude, pokus skončí `CertificateUnavailable`
  (opakuje se, není konečný). Import se nemění: certifikát jiného prostředí
  přijme (hostitel ho smí nahrát před `changeEnvironment`), hostitel si
  nesoulad zjistí `hasProductionPolicy()`. Produkční klíč se tak nikdy
  nepošle do playgroundu. ★
- b) Shodné certifikáty jen upřednostnit, nesoulad použít, když jiný
  není (produkce s jediným playground certifikátem dál skončí `Rejected`).
- c) Ponechat R60 (Q24) a issue zavřít.

Odpověď: A

**Q101 – #15 signál, že volání provedlo pokus.**
- a) `resubmit()` vyhodí novou výjimku `NothingToResubmit` (nese `saleId`
  a stav), když pod zámkem zjistí, že není co odeslat. **BREAKING** (R107
  dnes říká „vrátí beze změny a bez výjimky“). `register()` beze změny.
- b) Bez změny návratového typu: vrácená instance `Sale` nese, jaký pokus
  provedlo právě toto volání, po vzoru Eloquent `wasRecentlyCreated`
  (např. `Sale::attemptOfCall(): ?SubmissionAttempt`, neukládá se, každé
  volání `register()`/`reverse()`/`resubmit()` ji přepíše). `null` = volání
  nic nezkusilo (R26, `Confirmed`, `Verified`, čerstvá `Pending`).
  Neodeslaný pokus (`CertificateUnavailable`) se pozná `wasSent()`. ★
- c) Nové metody s výsledkovým objektem (`resubmitWithResult()` …).

Odpověď: A

**Q102 – #18 stažení tržby: API.** `Eet::withdraw(Sale $sale): Sale`
(a akce `WithdrawSale`) běží pod zámkem R43 (obsazený → `SaleLocked`).
Nový koncový stav `SaleStatus::Withdrawn` a event `SaleWithdrawn`. Stažená
tržba se už nikdy neodesílá (job, `eet:resubmit`, `resubmit()` ji vrátí
beze změny), nepočítá se do `isOverdue()`, `overdue()`,
`deadlineWithin()` ani `eet:status` a nevyvolá `SaleOverdue`
/`SaleDeadlineApproaching`. Tržbu, kterou stáhnout nejde, odmítne výjimka:
- a) `SaleNotWithdrawable` (obdoba `SaleNotReopenable`). ★
- b) `SaleAlreadySent` (název z issue).

Artisan příkaz pro stažení se nepřidává (issue ho nežádá).

Odpověď: A + artisan příkaz

**Q103 – #18 kdy je tržba „prokazatelně neodeslaná“.** Pokus se do
databáze zapíše až po síťovém volání (R28 platí jen pro tržbu), takže pád
procesu mezi odesláním a zápisem pokusu nezanechá stopu.
- a) Stáhnout jde jen tržbu `Unconfirmed`, která má aspoň jeden pokus
  a všechny její pokusy mají `wasSent() = false` (`CertificateUnavailable`),
  při volném zámku. `Pending` bez pokusu (pád před prvním pokusem nebo
  během něj) stáhnout nejde. Zbytkové riziko: pád uprostřed pokusu, kdy
  certifikát existoval; README to uvede. ★
- b) Jako a) a navíc před síťovým voláním zapsat značku „odesílá se“;
  tržba se značkou bez záznamu pokusu stáhnout nejde (změna schématu
  a R28).

Odpověď: A

**Q104 – #18 `register()` se stejnými daty po stažení.**
- a) Platí R26 beze změny: ve stejném prostředí vrátí staženou tržbu
  (stav `Withdrawn`), nic nového neuloží ani neodešle. Novou evidenci
  umožní jen změněné EIČ, prostředí nebo pořadové číslo (jako v issue). ★
- b) Stažená tržba se do R26/R27 nepočítá a vznikne nová (změna
  unikátních indexů).

Odpověď: A

**Q105 – #18 storno stažené tržby.** R49 stav originálu nekontroluje.
Storno stažené tržby by zaevidovalo zápornou tržbu bez kladné.
- a) Ponechat R49 (stejně jako u `Rejected` originálu je to odpovědnost
  hostitele), README upozorní. ★
- b) `reverse()` staženého originálu vyhodí novou výjimku a nic neuloží.

Odpověď: A

**Q106 – Verze vydání.** #17 je oprava, #14 mění chování výběru (produkční
tržba s jediným playground certifikátem skončí `Unconfirmed` místo
`Rejected`), #15 (b) a #18 přidávají API. Nový případ `SaleStatus::Withdrawn`
rozbije `match` hostitele bez `default` jen u tržby, kterou hostitel sám
stáhl.
- a) 2.2.0, změny vyjmenovat v changelogu („Added“, „Changed“, „Fixed“). ★
- b) 3.0.0 (BREAKING kvůli novému stavu tržby).

Odpověď: A

### Kolo 24 – doplňující otázky k odpovědím (2026-12-05)

**Q107 – Verze vs. Q101 → A.** Q106 (→ 2.2.0) počítal s Q101 b. Výjimka
`NothingToResubmit` mění chování `resubmit()` u tržby `Confirmed`,
`Verified` a čerstvé `Pending` (dnes návrat bez výjimky, R107), tedy
**BREAKING**. U `SaleLocked` (Q77) to vedlo na 2.0.0.
- a) Vydat jako 3.0.0. ★
- b) Přesto 2.2.0, v changelogu označit jako BREAKING (porušuje SemVer).
- c) Změnit Q101 na b) a zůstat u 2.2.0.

Odpověď: B (2026-12-05)

**Q108 – Artisan příkaz pro stažení (Q102 → A + příkaz).**
- a) `eet:withdraw {sale}` (jedno ID). Vypíše údaje tržby a vyžádá si
  potvrzení; `--force` potvrzení přeskočí (konvence Laravelu), bez
  interaktivního vstupu a bez `--force` nic neudělá. Exit kód `0` = tržba
  stažená; `1` = neexistující ID, `SaleNotWithdrawable`, `SaleLocked` nebo
  nepotvrzeno. ★
- b) Jako a), ale bez potvrzení.
- c) `eet:withdraw {--sale=*}` pro více tržeb (jako `eet:resubmit`).

Odpověď: A (2026-12-05)

### Kolo 24 – revize specifikace (reviewer, 2026-12-05)

Opravy bez nového rozhodnutí: přesný text otázky a výpisu `eet:withdraw`
a řádku přeskočené tržby v `eet:resubmit`; simulace souběžné duplicity
mimo savepoint balíčku (R114); testy podpisu produkčních tržeb certifikátem
testovací CA s politikou `…10.1.…`; R120 doplněn o důsledek Q104; R68
v kontraktu `withdraw()`.

**Q109 – Doplňky architekta nad rámec odpovědí.** Jsou to veřejný
kontrakt, proto ke schválení: `Sale::isWithdrawable()` (R117), factory
stavy `unsent()` a `withdrawn()`, R72 i pro `withdraw()` (rollback hostitele
by stažení vrátil, zatímco job mezitím tržbu vidí nepotvrzenou), výběr
certifikátu u `verifyConnection()` podle aktuálního prostředí poplatníka
(R60, R47), pořadí commit → `SaleWithdrawn` → uvolnění zámku (R116,
obdoba R113) a `eet:withdraw` u tržby, kterou stáhnout nejde, skončí bez
dotazu (R119).
- a) Schválit vše. ★
- b) Schválit s výjimkami (vypsat).

Odpověď: A (2026-12-05)

**Q110 – `resubmit()` stažené tržby.** Text Q102 říkal „`resubmit()` ji
vrátí beze změny“, Q101 → A ale zavádí `NothingToResubmit` pro tržbu, kterou
není co odeslat.
- a) `NothingToResubmit` se stavem `withdrawn` (jednotně s Q101). ★
- b) Vrátit beze změny bez výjimky (výjimka z R115).

Odpověď: A (2026-12-05)

**Q111 – Stažená tržba v `eet:status`.** Q102: „nepočítá se do
`eet:status`“.
- a) Objeví se jen v počtech podle stavu (R54 vypisuje všechny stavy), ne
  ve výpisech problémů a nemá vliv na exit kód. ★
- b) Nevypíše se vůbec, ani v počtech.

Odpověď: A (2026-12-05)

**Q112 – Pokus delší než TTL zámku.** (reviewer, doménové) Když pokus
přetáhne TTL zámku R43 (`response_timeout_ms` + 30 s; např. zaseknutá
databáze při zápisu výsledku), `withdraw()` zámek získá, vidí jen pokusy
`CertificateUnavailable` a tržbu stáhne. Pozdní pokus pak zapíše odeslaný
`Timeout`/`TransportError`, ale stav zůstane `Withdrawn` (R67), ačkoli
zpráva mohla do EET dojít; hostitel tržbu zaeviduje znovu. Pozdní
`Potvrzeni` stažení zvrátí už teď (R67).
- a) Jen uvést v README vedle rizika pádu procesu (R120). ★ (vyžaduje
  souběh dvou nepravděpodobných událostí: chybějící certifikát a vzápětí
  dostupný certifikát s pokusem přes TTL)
- b) Nové pravidlo: odeslaný pokus jiný než `Confirmed`, jehož výsledek se
  zapisuje do stažené tržby, ji vrátí do `Unconfirmed` (event
  `SaleUnconfirmed`, naplánuje se job).

Odpověď: A (2026-12-05)

### Kolo 24 – revize implementace (reviewer + security, 2026-12-05)

Opravy bez nového rozhodnutí: R15 doplněno o `DeadlockException` ze
savepointu R114 (Laravel ji uvnitř transakce hostitele vyhodí místo
`QueryException` i s bindingy, tedy s PEM a šifrovaným klíčem); R120
upřesněno, že zbytkové riziko Q103 zahrnuje každé selhání mezi odesláním
a zápisem pokusu (i chybu databáze, nejen pád procesu), jde o tutéž třídu
rizika; dočtení souběžně uloženého certifikátu po duplicitě zamykajícím
čtením (MySQL REPEATABLE READ); podmínka R117 i v podmíněném zápisu
`withdraw()`; drobné opravy README, Boost skillu a testů. Neprodukční
zařazení certifikátu s nečitelnou politikou je podle R60 (Q100) záměrné.
