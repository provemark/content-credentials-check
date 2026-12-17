# Handleiding voor beheerders

Voor wie ResourceSpace beheert bij een archief, museum of andere instelling, en
voor wie er de foto's beoordeelt. U hoeft niet te weten hoe Content Credentials
technisch werken. De techniek staat in de [README](../README.md).

Namen van knoppen en uitslagen zijn vetgedrukt, zoals ze op het scherm staan. Het
scherm noemt een foto of ander bestand een *bron*.

**In deze handleiding**

1. [Wat de plugin doet](#1-wat-de-plugin-doet)
2. [Installeren](#2-installeren)
3. [De eerste dag](#3-de-eerste-dag)
4. [Wat de uitslag betekent](#4-wat-de-uitslag-betekent)
5. [Foto's beoordelen](#5-fotos-beoordelen)
6. [Downloads](#6-downloads)
7. [Het rapport voor de privacyfunctionaris](#7-het-rapport-voor-de-privacyfunctionaris)
8. [Wat de plugin niet kan](#8-wat-de-plugin-niet-kan)
9. [Als iets niet werkt](#9-als-iets-niet-werkt)

## 1. Wat de plugin doet

De plugin kijkt bij elk bestand naar twee dingen.

- **Is het bestand veranderd sinds het werd ondertekend?** Steeds meer camera's
  en programma's zetten een digitale handtekening in een foto. Dat heet Content
  Credentials. De plugin controleert die handtekening.
- **Staan er persoonsgegevens in?** Een foto kan onzichtbare gegevens bevatten,
  zoals de plek waar die is gemaakt, het serienummer van de camera of een naam.
  De plugin meldt welke soort gegevens erin staan, en waar.

De plugin verandert nooit een origineel, en verstuurt niets naar buiten.

## 2. Installeren

Dit doet degene die de server beheert. De eisen en stappen staan in de
[README](../README.md#requirements). Controleer daarna twee dingen:

1. Ga naar **Controlepaneel** → **Systeem instellingen** → **Plugins: Plug-ins**,
   zoek *Content Credentials check* en klik op **Opties**. Dit is de
   instellingenpagina. Bovenaan hoort te staan: **De plugin werkt.**
2. Kijk onder **Bestaande bronnen**. Foto's die er al waren, worden op
   de achtergrond gecontroleerd door een vaste taak van ResourceSpace, de cron-taak.
   Het aantal hoort te dalen. Nieuwe foto's worden direct bij het uploaden
   gecontroleerd.

## 3. De eerste dag

Doe dit op de instellingenpagina, in deze volgorde.

### Kies een profiel

Het profiel bepaalt welke gegevens het eerst aandacht krijgen.

| Profiel | Voor wie |
|---|---|
| **Algemeen** | De meeste archieven en musea. |
| **Bronbescherming** | Als de maker van een foto gevaar kan lopen, zoals bij journalistiek of mensenrechten. Gegevens die naar de maker leiden, krijgen dan een hoger niveau. |

U kunt later wisselen; er hoeft niets opnieuw gecontroleerd te worden.

### Voeg vertrouwenslijsten toe

Iedereen kan een certificaat maken met elke naam erop. Een vertrouwenslijst zegt
welke uitgevers van certificaten u accepteert. De organisatie achter Content
Credentials, de C2PA, publiceert er twee.

1. Open
   [de map `trust-list`](https://github.com/c2pa-org/conformance-public/tree/main/trust-list)
   en download `C2PA-TRUST-LIST.json` en `C2PA-TSA-TRUST-LIST.json`.
2. Voeg onder **Vertrouwenslijsten** het eerste bestand toe met als gebruik **Voor
   ondertekenaars**, en het tweede met **Voor tijdstempels**.
3. Foto's met Content Credentials worden daarna vanzelf opnieuw gecontroleerd.

Voeg beide toe. Zonder de tweede lijst krijgen veel goede foto's de uitslag
"certificaat verlopen". Na 90 dagen herinnert de pagina u eraan dat er een nieuwe
versie kan zijn. Voeg dan eerst de nieuwe toe en verwijder daarna de oude.

### Geef collega's toegang

Alleen beheerders zien nu welke persoonsgegevens er zijn gevonden. Anderen geeft
u toegang per gebruikersgroep: **Controlepaneel** → **Systeem instellingen** →
**Gebruikersgroepen**, open de groep, **Start machtigingen beheerder**, en dan het
kopje **Content Credentials en persoonsgegevens**.

| Wie | Welk vakje |
|---|---|
| De privacyfunctionaris: alleen lezen | Kan de rapporten over persoonsgegevens lezen |
| Wie de foto's kent en beoordeelt | Kan ook bronnen beoordelen en de waarden zien |

Zij vinden het rapport in het menu onder hun eigen naam.

## 4. Wat de uitslag betekent

De uitslag staat op de pagina van elke foto, onder **Content Credentials**.
Iedereen die de foto in ResourceSpace kan bekijken, ziet die. Daar staat een hele
zin; in het rapport staat het korte woord uit deze tabel.

| Uitslag | Wat het betekent | Wat u doet |
|---|---|---|
| **Geverifieerd**, op een vertrouwenslijst | Niet gewijzigd sinds het ondertekenen, en een erkende uitgever staat in voor de ondertekenaar. | Niets. |
| **Intact** | Niet gewijzigd sinds het ondertekenen. Wie ondertekende, is niet bevestigd. | Niets. Er is niets mis. |
| **Certificaat verlopen** | Niet gewijzigd sinds het ondertekenen, maar het certificaat is inmiddels verlopen. Dat komt veel voor. | Meestal niets. Voeg de lijst voor tijdstempels toe als u die nog niet hebt. |
| **Kloppen niet** | Het bestand of de handtekening is veranderd of beschadigd. Dat kan opzet zijn, maar ook een gewone bewerking in een programma dat de handtekening niet bijwerkt. | Vraag na waar het bestand vandaan komt, en of er een eerdere versie is. |
| **Geen** | Er zit geen handtekening in. Dat geldt voor de meeste foto's. | Niets. |
| **Formaat niet gecontroleerd** | Dit soort bestand kan de plugin niet controleren. | Niets. |
| **Kon niet worden gecontroleerd** | Het bestand was niet te lezen. | Open het bestand zelf; het kan beschadigd zijn. |

Sommige bestanden bestaan uit meer delen, zoals een telefoonfoto met extra
beeldgegevens. Is een optioneel deel na het ondertekenen verwijderd, dan kan de
uitslag nog steeds een van de eerste drie zijn. Op de pagina van de foto staat dan
dat het bestand als geheel niet meer is zoals het werd ondertekend, maar elk deel
dat erin zit wel. In het rapport staat dat niet.

**Geen enkele uitslag zegt of een foto de waarheid toont.** Ook een echte,
ondertekende foto kan in scène zijn gezet of door een computer zijn gemaakt.

## 5. Foto's beoordelen

Onder de uitslag staat bij **Persoonsgegevens** wat er is gevonden, met een niveau:
**Hoog**, **Middel** of **Laag**. Het niveau zegt waar u het eerst naar kijkt. Het
is geen juridisch oordeel: of iets openbaar mag zijn, beslist u.

### Eén foto

1. Lees welke gegevens er zijn gevonden, en het advies erbij.
2. Klik op **Waarden bekijken** om te zien wat er precies staat, zoals de plek of
   de naam. Die pagina wordt nergens bewaard.
3. Mag het bestand zo worden gebruikt? Klik op **Markeer als beoordeeld**. Uw naam
   en het tijdstip worden bewaard.

Mag het niet? Markeer de foto dan niet. Wat er met een download gebeurt, regelt u
in [hoofdstuk 6](#6-downloads).

Een markering telt niet meer als het bestand verandert of als er iets nieuws in
wordt gevonden. Met **Markering weghalen** maakt u een vergissing ongedaan.

### Veel foto's

1. Open het **Content Credentials-rapport**, via de instellingenpagina of het menu
   onder uw naam. Wilt u één collectie doen, open het rapport dan via de acties van
   die collectie.
2. Kies **Samen beoordelen**. Foto's met dezelfde soorten gegevens staan bij elkaar,
   hoogstens 100 per pagina.
3. Bekijk elke foto en vink aan wat in orde is. Er is niets vooraf aangevinkt.
4. Klik op **Aangevinkte bronnen markeren als beoordeeld**. Met **Deze markeringen
   weghalen** kunt u dat direct terugdraaien.

Begin met niveau **Hoog**. Een collectie tegelijk werkt het prettigst.

### Zoeken

Typ in het zoekvak van ResourceSpace:

| Zoekopdracht | Vindt |
|---|---|
| `!c2pahigh`, `!c2pamedium`, `!c2palow` | foto's met dit niveau |
| `!c2pakind:location` | foto's met een GPS-locatie |
| `!c2painvalid` | foto's waarvan de Content Credentials niet kloppen |
| `!c2paexpired` | foto's met een verlopen certificaat |

## 6. Downloads

De plugin doet bij downloads niets, tot u dat instelt. De instelling **Downloads
van niet-beoordeelde bestanden met persoonsgegevens van niveau Hoog** geldt voor
gebruikers en voor deellinks. Beheerders krijgen altijd het origineel. Een foto
die is beoordeeld, wordt gewoon gedownload zoals die is.

| Keuze | Wat een gebruiker krijgt | Past bij |
|---|---|---|
| **Uit** | Het origineel. | De eerste weken, terwijl u bekijkt wat er is gevonden. |
| **Waarschuwen** | Het origineel, met een waarschuwing erboven. | Eigen medewerkers die zelf kunnen oordelen. |
| **Blokkeren** | Niets, tot iemand de foto heeft beoordeeld. | Gevoelige collecties, als er iemand is die tijd heeft om te beoordelen. |
| **Opschonen** | Een kopie zonder deze gegevens en zonder Content Credentials. | Een collectie die veel door buitenstaanders wordt gebruikt. |
| **Opschonen en ondertekenen** | Zo'n kopie, ondertekend met het certificaat van uw eigen organisatie. | Organisaties met een eigen certificaat. De serverbeheerder stelt dit in. |

Let op:

- **Wacht met blokkeren of opschonen tot de bestaande foto's zijn gecontroleerd.**
  Een foto die nog niet is gecontroleerd, wordt behandeld alsof er iets in kan
  staan.
- **Opschonen werkt voor JPEG, PNG, WebP en TIFF van één pagina.** Andere
  bestanden worden geblokkeerd.
- **Wat op de foto zelf te zien is, blijft staan**: een gezicht, een kenteken, een
  naambordje.

Twee andere instellingen:

- **Bestanden met Content Credentials ongewijzigd downloaden.** Zet dit aan als u
  Content Credentials wilt bewaren: ResourceSpace kan ze anders bij een download
  kapotmaken. Onder **Downloads en Content Credentials** staat of dat bij u zo is.
  De persoonsgegevens in die bestanden blijven er dan ook in staan.
- **Koppelen aan het origineel.** Alleen bij opschonen en ondertekenen. De kopie
  verwijst dan naar het origineel. Iedereen kan de namen van eerdere ondertekenaars
  blijven lezen.

## 7. Het rapport voor de privacyfunctionaris

Op de instellingenpagina en in het rapport staat een link naar **Rapport voor de
privacyfunctionaris**. U kunt het afdrukken of als pdf bewaren, voor de hele
bibliotheek of voor één collectie. Het toont:

- hoeveel foto's er zijn gecontroleerd;
- hoeveel foto's elke soort persoonsgegevens bevatten;
- hoeveel er zijn beoordeeld, en door wie;
- wat een download vandaag zou opleveren.

Het bevat aantallen en soorten, nooit een adres of een andere waarde uit een foto.
De namen van de beoordelaars staan er wel in. Let daarop als u het rapport deelt.

De plugin bewaart zelf ook persoonsgegevens: de naam van de ondertekenaar, en wie
wat beoordeelde. In de [README](../README.md#privacy) staat precies wat, en voor
wie het zichtbaar is. Dat kunt u gebruiken voor uw verwerkingsregister.

## 8. Wat de plugin niet kan

- **Zeggen of een foto echt is.** De plugin ziet alleen of het bestand is veranderd
  sinds het ondertekenen.
- **Alles vinden.** De plugin zoekt op vaste plaatsen. "Geen persoonsgegevens
  gevonden" is geen garantie. Gezichten en tekst in beeld ziet de plugin niet.
- **Elke weg naar een bestand afsluiten.** Wie het rechtstreekse adres van een
  bestand op de server kent, kan het soms buiten ResourceSpace om openen. Vraag uw
  serverbeheerder dit af te sluiten. De [README](../README.md#limitations) noemt de
  andere wegen.
- **Alternatieve bestanden en voorbeeldweergaven controleren.** Alleen het
  oorspronkelijke bestand wordt bekeken.
- **Bijhouden wie wat heeft gedownload.**

## 9. Als iets niet werkt

| Wat u ziet | Wat u doet |
|---|---|
| **De plugin werkt niet** | In de tabel eronder staat welke eis ontbreekt. Geef die door aan de serverbeheerder. |
| Het aantal niet-gecontroleerde bronnen daalt niet | De cron-taak draait niet. Vraag de serverbeheerder `batch/cron.php` dagelijks of vaker te laten draaien. |
| Een foto is na het toevoegen van een lijst nog steeds niet vertrouwd | De foto is nog niet aan de beurt geweest; op de instellingenpagina staat hoeveel er nog moeten. Of de uitgever staat niet op de lijst. Dat komt ook bij bekende merken voor. |
| **De vertrouwenslijsten kunnen niet worden gebruikt** | Verwijder de lijsten en voeg ze opnieuw toe. |
| **Ondertekenen werkt niet** | De reden staat erachter. Vaak is het certificaat verlopen. Tot het is opgelost, worden deze downloads geblokkeerd. |
| Een gebruiker kan een foto niet downloaden | Beoordeel de foto, of kies een andere instelling bij downloads. |
| Een collega ziet geen persoonsgegevens | De gebruikersgroep heeft het recht niet. Zie [Geef collega's toegang](#geef-collegas-toegang). |

Schakelt u de plugin uit met **Deactiveren**, dan blijven de resultaten bewaard. De foto's zelf zijn
nooit veranderd.
