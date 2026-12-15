# Tarkistusraportti

## Tehty

- Selain: Chromium, Playwright. Sisältö sijoitettiin nykyisen sivuston headerin
  sisältävään staattiseen esikatseluun tämän repositorion teematyyleillä ja logolla.
  Valikkolinkin julkaisutavoite **Yhdistyksille** oli mukana esikatselussa.
- Molemmissa sivuissa tasan yksi H1 Drupalin sivuotsikkoa vastaavassa kohdassa.
  Sisältöfragmentit eivät lisää toista H1:tä. Aloitussivulla kuusi pääosiota.
- axe-core 4.10.3: **0 havaittua rikkomusta** kummankin sivun main-alueessa.
  Tarkistuksen rajaus on muokattu sisältö, ei koko aiemman sivuston auditointi.
- Ei vaakasuuntaista sivuvieritystä leveydellä 1280 tai 320 CSS-pikseliä,
  eikä 320 pikselin leveydessä kaksinkertaisella tekstikoolla. Pitkät shortcode-
  ja syöte-esimerkit vierivät omassa näppäimistöllä kohdistettavassa pre-lohkossa.
- Näppäimistön Tab-kierrossa sisältölinkkien näkyvä focus-ääriviiva tarkistettiin.
  Olennaiset sisällöt ja ohjenavigaatio näkyivät myös JavaScript pois käytöstä.
  Näillä sivuilla myös mobiiliheaderin linkit näytetään ilman JS-valikon avausta.
- Saavutettavuuspuun otsikot, listat ja linkkien järjestys käytiin läpi. Koristeellinen
  nuoli ei kuulu saavutettavuuspuuhun. Kaavio toimii myös tavallisena tekstinä/listana.
- Kaikki runkojen sisäiset ankkurit ja `/kayttoohje#…`-ristiviittaukset ratkesivat
  valmiiden HTML-fragmenttien tunnisteisiin. Otsikkotasot ja kuvaavat linkkitekstit
  tarkistettiin. FAQ-vastauksia ei piiloteta avattavien elementtien taakse.
- CTA-kohteet `/user/register`, `/calendar`, syötteen muodostaja, kolme konkreettista
  ICS-esimerkkiä sekä ICS Calendarin ja Tilastokeskuksen linkit palauttivat HTTP 200.
- Drupalin oikea FilterHtml-suodatin säilytti lisättyjen HTML-sääntöjen kanssa
  luokat, ankkurit, pre/code-lohkot, tabindexin, navigaation aria-labelin ja
  koristeellisen nuolen aria-hidden-attribuutin. HTML-suodatusta ei poistettu.
- PHP-syntaksi ja muokattujen YAML-tiedostojen jäsennys läpäisivät tarkistukset.

Koneelliset yhteenvedot ovat `accessibility-results.json` ja `link-results.json`.
Näiden tarkistusten ympäristö ei ollut käynnissä oleva paikallinen Drupal:
Drush ei saanut yhteyttä tietokantaan. Luonnosskriptiä ei ajettu tallentavassa
muodossa, eikä elävää sivustoa muutettu.

## Toistaminen

Asenna kehitysympäristöön `beautifulsoup4` ja `playwright` sekä Playwrightin Chromium
ja sen järjestelmäriippuvuudet. Testin JavaScript on vain saavutettavuustyökalu;
sivuille ei lisätä JavaScriptiä.

```sh
curl -fsSL https://tapahtumat.vihreat.fi/ohje -o /tmp/calendar-ohje-source.html
curl -fsSL https://cdnjs.cloudflare.com/ajax/libs/axe-core/4.10.3/axe.min.js -o /tmp/calendar-axe.min.js
python3 doc/association-help/check.py /tmp/calendar-ohje-source.html /tmp/calendar-axe.min.js
```

Skripti tuottaa `/tmp/preview-landing.html`, `/tmp/preview-instructions.html`,
kuvakaappaukset `/tmp/association-landing.png`, `/tmp/association-instructions.png`
ja saavutettavuuspuut `/tmp/association-*-accessibility.txt`. HTML-esikatselut
säilyttävät sivujen julkaisuun tarkoitetut linkit; `/kayttoohje` ei ole vielä
julkaistu elävään sivustoon.

## Ennen julkaisua tarvittava ihmisen tarkistus

Tarkista aidossa Drupal-esikatselussa välimuistit, otsikkolohko, tekstieditorin
säilyttämä HTML, mobiiliasettelu ja oikea selaimen zoom (200 % ja 400 %).
Kaksinkertainen tekstikoko on testattu; se ei yksin korvaa selaimen zoom-testiä.
Kokeile sivut myös varsinaisella ruudunlukijalla. Saavutettavuuspuun tarkastelua
ei tässä raportoida käyttäjällä tehdyksi ruudunlukijatestiksi.

Pyydä yhdistyksen tapahtumajärjestäjältä lyhyt arvio ilman teknisten ohjeiden lukemista:

1. Miten selittäisit omin sanoin, missä tapahtuma lisätään ja missä se näkyy?
2. Mikä hyöty auttaisi omaa yhdistystäsi?
3. Mistä aloittaisit käytön, ja onko WordPress mielestäsi pakollinen?

Hyväksyntä: järjestäjä erottaa yhteiseen kalenteriin lisäämisen vapaaehtoisesta
verkkosivuintegraatiosta ja löytää tunnushakemuksen. Tätä osallistujalla tehtävää
arviota ei ole vielä tehty eikä sen tuloksia ole keksitty.
