# Lynxdocs Document Manager

## Instalacija
WordPress → Dodaci → Dodaj novi → Učitaj dodatak → odaberi `custom-document-manager.zip` ([preuzmi najnoviju verziju](https://github.com/renatocacinci-lab/custom-document-manager/releases/latest/download/custom-document-manager.zip)) → Aktiviraj.
U izborniku se pojavljuje **Dokumenti**.

## Korištenje
- **Dokumenti → Kategorije**: kategorije i podkategorije (možeš ih dodavati i izravno na stranici za bulk upload).
- **Dokumenti → Bulk upload**: odabereš kategoriju, povučeš datoteke i klikneš „Učitaj”. Dva načina:
  - *svaka datoteka je zaseban dokument*: naziv dokumenta je naziv datoteke;
  - *sve datoteke u jednom dokumentu (paket)*: posjetitelj može preuzeti svaku datoteku zasebno ili sve odjednom kao ZIP.
- **Dokumenti → Svi dokumenti**: filter po kategoriji, broj datoteka, veličina i broj preuzimanja.
  U uređivanju dokumenta možeš dodavati, uklanjati i premještati datoteke te uključiti „Samo za prijavljene”.

## Shortcode
Zadani prikaz je **navigacija po razinama**. Na vrhu su kartice kategorija s brojem dokumenata, a klikom se ulazi u kategoriju.
Unutra su kartice podkategorija i dokumenti te razine, a putanja na vrhu (npr. Dokumenti › Sjednice › Sjednice 2025) vodi natrag.
Pretraga traži unutar trenutne kategorije i svih njezinih podkategorija.

| Primjer | Što prikazuje |
|---|---|
| `[dokumenti]` | sve kategorije kao kartice |
| `[dokumenti kategorija="sjednice"]` | navigaciju koja kreće od kategorije Sjednice (posjetitelj ne može izaći iz nje) |
| `[dokumenti kategorija="zapisnici,odluke"]` | samo te dvije kategorije kao kartice na vrhu |
| `[dokumenti id="123"]` | jedan dokument |
| `[dokumenti prikaz="grupirano"]` | stari prikaz: sve kategorije jedna ispod druge |
| `[dokumenti prikaz="lista"]` | ravnu listu bez kategorija |

Ostali atributi:
- `poredak="naziv"` – dokumenti po nazivu (zadano: najnoviji prvi)
- `poredak_kategorija="naziv_obrnuto"` – kartice obrnutim redom, npr. da „2025” bude ispred „2024”
- `naslov="Arhiva dokumenata"` – naziv prvog koraka u putanji (zadano: „Dokumenti”)
- `pretraga="ne"`, `prikazi_preuzimanja="da"`
- `pdf="preuzmi"` – PDF-ovi se preuzimaju kao i ostale datoteke (zadano: `pdf="preglednik"`, otvaraju se u pregledniku)

Svaki dokument prikazuje naziv, datum, veličinu i tipku **Preuzmi**.
PDF dokumenti umjesto toga imaju tipku **Otvori**, koja PDF otvara u novoj kartici preglednika, i ispod nje link **Preuzmi** za spremanje na računalo.
U paketima se PDF datoteke s popisa također otvaraju u pregledniku, a „Preuzmi sve (ZIP)” radi kao i prije.
Otvaranje u pregledniku računa se kao preuzimanje u brojaču.
Opis kategorije (Dokumenti → Kategorije) prikazuje se ispod naslova kategorije.
Boju mijenjaš u CSS-u teme: `.cdm-docs { --cdm-accent: #c00; }`
Na jednoj stranici koristi samo jedan shortcode s navigacijom.

## Prelazak s WordPress Download Managera
1. Napravi backup baze i mape `wp-content/uploads`.
2. Otvori **Dokumenti → Uvoz iz WPDM**, odaberi sve ili samo neke kategorije i pokreni uvoz.
3. Pregledaj zapisnik. Dokumenti označeni crveno nisu uvezeni ili im nedostaje datoteka.
4. Provjeri nekoliko dokumenata na stranici, pa deaktiviraj Download Manager.
   Stari shortcodeovi `[wpdm_package id=…]` i `[wpdm_category id=…]` i dalje rade jer ih ovaj plugin preuzima.
5. Kad sve provjeriš, možeš obrisati Download Manager i mapu `uploads/download-manager-files`.

Uvoz se može ponoviti jer se već uvezeni dokumenti preskaču. Datoteke spremljene izvan servera (Google Drive, Dropbox…) ne uvoze se automatski.

## Ažuriranja (GitHub)
Plugin provjerava nove verzije u repozitoriju **renatocacinci-lab/custom-document-manager**
(polje `Update URI` u zaglavlju `custom-document-manager.php`). Kad izađe nova verzija, u WordPressu se pojavi
uobičajena obavijest „Dostupno je ažuriranje” i plugin se ažurira jednim klikom. Popis promjena vidiš preko „Prikaži detalje”.
WordPress provjerava ažuriranja dvaput dnevno, a odmah ih možeš provjeriti linkom **Provjeri ažuriranja** na popisu dodataka.

Isto polje sprječava da WordPress plugin zamijeni nekim istoimenim pluginom s wordpress.org.

Ovaj repozitorij je javan, pa token nije potreban. **Privatni repozitorij** (samo za privatnu kopiju plugina): na GitHubu napravi token (Settings → Developer settings →
Fine-grained tokens → Generate new token):
- Repository access: *Only select repositories*, odaberi `custom-document-manager`
- Permissions → Repository → *Contents: Read-only*

Zatim u `wp-config.php`, iznad retka „That's all, stop editing”, dodaj:

    define( 'CDM_GITHUB_TOKEN', 'github_pat_...' );

Token ima rok trajanja. Kad istekne, na popisu dodataka pojavi se crvena poruka i treba napraviti novi.

## Napomene
- Najveću veličinu datoteke određuje hosting (`upload_max_filesize`). Broj datoteka po uploadu nije ograničen jer se šalju jedna po jedna.
- Datoteke se spremaju u medijateku. Postavka „Samo za prijavljene” štiti link za preuzimanje, ali ne i izravan URL datoteke u `/wp-content/uploads/`.
