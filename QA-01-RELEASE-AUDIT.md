# QA-01 — Završni audit BuilderLog izdanja

**Odluka za produkciju — NO-GO.** Stari PWA može da evidentira nenamernu preplatu kroz dugme „Izmiri saldo“. Izolovana HTTP provera je potvrdila i da običan radnik može da knjiži ograničenu isplatu drugom radniku iz iste kompanije, da izmiri njegov saldo i da menja zaduženja šefova. Android tokovi nisu mogli da se potvrde.

Predmet audita je lokalni radni skup na `f8031f2` uz lokalnu reviziju BL-04-R1 i prethodne lokalne BL-01 izmene. BL-04-R1 još nije commitovan. Auditu su dostupni PWA izvor i backend. U repozitorijumu su od Android materijala pronađeni resursi i dizajn. Nisu pronađeni izvor Android aplikacije, APK ni AAB. Komentar u PWA kodu o Android decimalama nije dokaz ponašanja objavljenog Android klijenta.

## Završna revizija autorizacije

**Aktuelni status je NO-GO zbog potvrđenog PWA sravnjivanja.** Nalaz o neovlašćenim finansijskim upisima ispod opisuje stanje pre ispravke. Pet finansijskih write ruta sada zahtevaju aktivnog administratora. Čitanja su razdvojena prema ulozi, kompaniji, vlasništvu i dodeli gradilišta. Opseg sopstvenih isplata primenjuje se pre filtera i paginacije. BL-05 ostaje read-only.

Ponovljena je proba stvarnog PWA komponentnog koda u Node-u, uz odgovor lokalnog API-ja. Klik na „Izmiri saldo“ formirao je POST od 6.000 iako je stvarno trenutno potraživanje 1.000. Lokalni API prihvatio je generisani zahtev i knjižio saldo −5.000. React komponente i postojeći parser su izvršeni, uz simuliran transport i bez pokretanja kompletnog UI-ja u browseru.

U drugoj probi stvarni API odgovor koji sadrži vozačku i menadžersku otpremnicu prosleđen je postojećim PWA parserima. Administratorski parser je prijavio grešku za celu listu na null atribuciji. Ugnježdeni manager parser uspešno je obradio obe stavke. Aktivacija BL-02 ostaje izdvojena od finansijske autorizacije.

Završna provera je dala 76 uspešnih Feature testova i 13 preskočenih na SQLite-u. Na MySQL 8.4 prošlo je 14 ciljanih finansijskih testova, šest transfer testova, četiri testa konkurentnosti intervala i šest finansijskih trka. Na lokalnom postojećem route cache-u ponovljena je provera svih pet finansijskih write ruta. Autorizacija prolazi kroz aktuelni FormRequest i kontroler. Route i config cache treba obnoviti pri pripremi izdanja zbog zastarelih definicija i konfiguracije.

## Nalazi

### P0 — PWA sravnjivanje šalje ručnu isplatu

- PWA ima jedno mesto koje poziva `POST /api/v1/worker-payments`. Funkciju `save()` dele ručna forma i potvrda modala „Izmiri saldo“. Pretraga PWA izvora nije pronašla poziv `pay-outstanding` niti drugi ekran koji samostalno knjiži sravnjivanje. Ekran detalja radnika otvara isti ekran isplata. [Ekran isplata](BuilderLogPWA/src/com/s2d2/builderlog/screens/admin/AdminWorkerPaymentsActivity.jsx#L15), [Detalji radnika](BuilderLogPWA/src/com/s2d2/builderlog/screens/admin/AdminWorkerDetailsActivity.jsx#L43)
- PWA učitava salary sa `date_from` i `date_to`. Dugme proverava filtrirani `outstanding > 0`, a potvrda šalje taj iznos ručnim POST-om. Parser ne čita `can_pay` ni `current_outstanding`. [Salary parser](BuilderLogPWA/src/com/s2d2/builderlog/network/Session.js#L674)
- Na izolovanoj bazi, radnik sa periodičnim `outstanding = "6000.00"` i trenutnim `current_outstanding = "1000.00"` dobio je `201` kada je poslat isti payload koji formira postojeći PWA. Upisana je isplata `"6000.00"`, završni saldo `"-5000.00"` i novonastala preplata `"5000.00"`. Proba je izvedena direktno na lokalnom HTTP kernelu. PWA UI je pregledan statički.
- „Nova isplata“ ne zavisi od `can_pay`. Lokalni validator traži pozitivan iznos sa preciznošću do pare i proverava granicu tipa `Long`. Ne poredi iznos sa saldom, pa ne sprečava dozvoljenu preplatu. Forma šalje JavaScript `Number`, dok server prihvata i decimalni string. Prikaz salda odbacuje pare konverzijom u `BigInt`, a istorija isplata ih odbacuje preko `Math.trunc`. Iznos `"0.99"` zato može izgledati kao nula, a stari settle tok može poslati i premali iznos. [Validacija forme](BuilderLogPWA/src/com/s2d2/builderlog/screens/admin/AdminWorkerPaymentsActivity.jsx#L40), [Saldo](BuilderLogPWA/src/com/s2d2/builderlog/expenses/WorkerSalaryBalance.js#L53), [Istorija isplata](BuilderLogPWA/src/com/s2d2/builderlog/expenses/WorkerPayment.js#L7)

### P0 — Stare finansijske write rute nemaju odgovarajuću role zaštitu

Na lokalnim sintetičkim podacima prijavljen običan radnik iz iste kompanije dobio je sledeće rezultate.

| Operacija | Potvrđeni rezultat |
|---|---|
| `POST /api/v1/worker-payments` za kolegu unutar pozitivnog salda | `201`, isplata upisana. R1 proširuje pravilo preplate samo za administratora, ali zadržava prethodnu mogućnost ograničene isplate za ostale role. |
| `GET /api/v1/worker-payments/{worker}/pay-outstanding` za kolegu | `201`, izmirenje upisano. Postoji provera kompanije i salda, a provera role izostaje. |
| `POST/PATCH/DELETE /api/v1/cash-advances` | Sva tri zahteva vraćaju `200`. Radnik je kreirao, izmenio i obrisao zaduženje šefa. |
| Isplata radniku druge kompanije | Odbijena postojećim poslovnim `500`. |

Pred release je potrebno potvrditi matricu dozvoljenih aktera za isplate, izmirenja i zaduženja šefova, pa sprovesti i testirati server-side zabrane za ostale uloge. UI kontrola ne može da zameni autorizaciju API-ja. [Rute](routes/api.php#L250), [Ručna isplata](app/Actions/WorkerPayment/CreateWorkerPaymentAction.php#L39), [Izmirenje](app/Actions/WorkerPayment/PayWorkerOutstandingAction.php#L18), [Zaduženja](app/Services/CashAdvanceService.php#L48)

### P1 — Stari finansijski pregledi izlažu podatke unutar kompanije

Običan radnik dobija `200` za listu isplata kompanije, finansijsku karticu kolege, `GET /api/v1/admin/construction-financial-summary` i stari `GET /api/v1/financial-summary`. Ovo su zasebni nalazi za odobravanje vidljivosti finansijskih podataka. U istoj probi **BL-05** i administratorski salary listing vraćaju `403` običnom radniku, a pojedinačna kartica radnika druge kompanije vraća `404`. [Čitanje isplata](app/Services/WorkerPaymentService.php), [Salary servis](app/Services/WorkerSalaryService.php), [Kompanijski izveštaj](app/Http/Controllers/ConstructionFinancialSummaryController.php), [Stari pregled šefova](app/Http/Controllers/FinancialSummaryController.php)

## Acceptance kriterijumi

| Kriterijum | Status |
|---|---|
| Administrator može evidentirati jednu ručnu isplatu za validan pozitivan iznos i bez pozitivnog salda, zarade ili satnice. | **Prošao.** Direktna preplata je deo jedne isplate. |
| Plaćanje može prebaciti saldo u minus, buduća zarada pokriva preplatu, a istorijski snapshot ostaje isti. | **Prošao.** Potvrđeni su prenos između perioda i odvojeni istorijski i trenutni iznosi. |
| `pay-outstanding` izmiruje isključivo trenutno pozitivno i podobno potraživanje do nule. | **Prošao.** Nula i minus ne kreiraju isplatu. Postojeća provera nedostajuće satnice važi za izmirenje. |
| Obe operacije beleže snapshot u transakciji. Konkurentna izmirenja ne dupliraju isplatu. | **Prošao.** Dve različite administratorske ručne isplate mogu obe proći. |
| Postojeće attendance akontacije i istorijski `worker_advances` podaci su očuvani. | **Prošao.** Stare akontacije računaju se jednom. Samostalne rute vraćaju `404`. Referentni manifest ima 54 migracije. Produkcijski sadržaj istorijske tabele nije proveravan. |
| BL-05 je read-only, sa izolacijom kompanije i sopstvenom autorizacijom. | **Prošao.** Formula zaduženja minus troškovi je očuvana. |
| Stari klijenti ne mogu slučajno poslati ručnu isplatu iz toka sravnjivanja. | **Pao za PWA.** Android nepotvrđen. |
| Finansijske write operacije zaustavljaju neovlašćene role. | **Pao.** Potvrđeni su neovlašćeni finansijski upisi unutar iste kompanije. |

## API compatibility matrica

| Endpoint | Request i metoda | Odgovor | Kompatibilnost |
|---|---|---|---|
| `POST /api/v1/worker-payments` | Isti `worker_id`, `amount`, `date`, opcioni `note`. | Isti envelope i `201`. Aditivni `balance_before`, `balance_after` i `overpayment_amount`. | Ručna forma je strukturno kompatibilna. Stari PWA settle tok blokira produkcijsku aktivaciju. |
| `GET /api/v1/worker-payments/{worker}/pay-outstanding` | Ista metoda, bez tela. | `201` za stvarno pozitivno podobno potraživanje, postojeća poslovna greška `500` kada izmirenje nije moguće. Snapshot-i su aditivni. | Koristiti samo kao eksplicitnu akciju korisnika. Ovaj GET knjiži isplatu. |
| `GET /api/v1/worker-payments` i `GET /api/v1/worker-payments/{workerPayment}` | Isti filteri i ID. | Tri snapshot polja su decimalni stringovi ili `null` za istorijske zapise. | Aditivni odgovor. Proveriti odobrenu vidljivost. |
| Pojedinačni i administratorski salary GET | Postojeći filteri. | `balance` i `current_balance` su potpisani. `current_outstanding` i `can_pay` služe izmirenju. `outstanding` u pojedinačnom filtriranom pregledu ostaje periodičan. Aditivan je istorijski zbir preplata iz isplata. | Stari PWA parser ignoriše nova polja i skraćuje decimale. |
| `GET /api/v1/admin/construction-financial-summary` | Isti parametri. | Ceo iznos ulazi u `worker_payments`. Aditivan je zbir zabeleženih preplata iz isplata. | Aditivni odgovor. Proveriti odobrenu vidljivost. |
| `GET/POST /api/v1/worker-advances` | Rute povučene. | `404`. | Namerna promena BL-04-R1. U pregledanom PWA nema potrošača. Android nepotvrđen. |
| Attendance akontacije, `cash-advances` i BL-05 statement GET | Isti API ugovori. | Očuvani obračuni i atribucija. BL-05 samo čita podatke. | Stare role dozvole za zaduženja izdvojene su kao blokirajući nalaz. |

## Deployment checklista

- [ ] Razdvojiti „Nova isplata“ i „Izmiri saldo“ u svakom podržanom klijentu. Ručna forma koristi postojeći POST. Potvrda sravnjivanja poziva `pay-outstanding` bez iznosa i bez fallback POST-a.
- [ ] Učitavati `can_pay` i `current_outstanding` za dugme i potvrdu sravnjivanja. Ručni unos ostaje dostupan kada je `can_pay=false`. Sačuvati pare u prikazu i ručno slati normalizovan decimalni string. Proveriti i iznose ispod jednog dinara.
- [ ] U stagingu proveriti oba toka kada periodični i trenutni saldo nisu isti, kao i nulti i negativni saldo, nedostajuću satnicu i konkurentni klik. Write GET pokretati samo na potvrdu, uz zaštitu od duplog klika, prefetch-a, keširanja i automatskog retry-ja.
- [ ] Pregledati stvarni Android build. Dokazati bezbedno ponašanje najstarije verzije kojoj se dozvoljava pristup ili sprečiti pristup nepregledanim verzijama.
- [ ] Sprečiti da stari PWA bundle, otvorena sesija ili prethodno instalirana verzija i dalje može da koristi nebezbedan ekran nakon aktivacije. Sama objava novog PWA bundle-a nije dokaz da je stari tok nedostupan. Ne razlikovati nameru POST-a po iznosu.
- [ ] Odobriti i proveriti autorizaciju isplata, izmirenja, zaduženja i finansijskih čitanja za administratora, šefa, radnika, vozača, operatera i drugu kompaniju. P0 write nalazi su zatvoreni i testirani lokalno. Ponoviti provere nad kandidatom za izdanje.
- [ ] Na odobrenom staging snapshot-u proveriti forward migraciju i manifest od 54 migracije. Sačuvati `worker_advances` i audit reference. Eventualni prenos starih finansijskih redova zahteva posebnu odluku. Plan povratka treba da sačuva već upisane payment snapshot-e.
- [ ] Obnoviti Laravel route i config cache iz kandidata za izdanje. Lokalni postojeći cache je stariji od izmena i ne sadrži oba konfiguraciona ključa.
- [ ] Izdanje mora odgovarati testiranom commitu, uz svesnu odluku o lokalnim BL-01 izmenama i konfiguraciji. Ako se planira aktivacija BL-02, posebno zatvoriti postojeći PWA problem sa nullable `site_manager` ili zadržati BL-02 isključen. [PWA parser otpremnica](BuilderLogPWA/src/com/s2d2/builderlog/network/Session.js#L2493)

## Dokazi verifikacije

- `php artisan test --testsuite=Feature` na izolovanom SQLite-u — 73 prošla, 0 padova, 13 preskočenih, 1263 provere. Pokriveni su BL-01 do BL-05, uz BL-04-R1 očekivanja.
- Dodatna lokalna HTTP provera reprodukovala je stari PWA payload i proverila autorizaciju i uklonjene rute. Korišćeni su isključivo sintetički zapisi u memoriji.
- Namenski MySQL 8.4 — svih šest konkurentnih scenarija je ponovo prošlo. Potvrđene su dve ručne isplate, dva izmirenja, ručna isplata sa izmirenjem, attendance akontacijom, korekcijom zarade i machine sinhronizacijom. Prošla je i zaštita od rollback-a koji bi uklonio upisane snapshot-e.
- `ClientDatabaseTransferTest` na izolovanom MySQL 8.4 — 6 prošlo, 76 provera. Od 13 preskočenih u SQLite paketu, šest transfer testova naknadno je izvršeno. Zasebni rebuild paket i postojeći konkurentni testovi intervala nisu ponavljani u ovom auditu.
- OpenAPI 3.1.2 proveren je u odnosu na BL-05. Uklonjene su dve operacije na `/worker-advances`. Preostali request body ugovori su isti. Snapshot-i su dokumentovani kao `string|null`.
- `php artisan scramble:analyze --fail-on-empty` prolazi sa četiri postojeća upozorenja.

QA je dokumentaciona izmena. Aplikacioni kod, PWA, Android, postojeća konfiguracija i prethodne lokalne izmene su sačuvani. Korisničke baze, deployment i Git istorija nisu bili predmet izvršavanja.
