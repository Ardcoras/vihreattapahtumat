# Yhdistyksille suunnatut ohjesivut

Toteutus on tämän kalenterin varsinaisessa repositoriossa ja teemassa
`vihreat_tapahtumat`. TYY-tiedostoja ei ole muokattu. Mitään ei ole julkaistu
elävään sivustoon, eikä kirjautumis-, oikeus- tai integraatiotyönkulkuja muuteta.

## Sivut ja julkaisemattomat tarkistusversiot

| Kohdepolku | Drupal-otsikko | Runko |
|---|---|---|
| `/ohje` | Tapahtumakalenteri yhdistyksille | `landing.html` |
| `/kayttoohje` | Tapahtumakalenterin käyttöohjeet | `instructions.html` |

Runkoihin ei kuulu H1-otsikkoa: Drupalin sivun otsikkolohko tuottaa sivun ainoan
H1:n. Aloitusviesti on H2. Aloitussivulla on kuusi osiota; ehdokkaat ja Discord
ovat mukana hyötyosiossa ja saavat tarkemmat ohjeet käyttöohjesivulla.

Voit valmistella tavallisia, julkaisemattomia Drupal-sivuja:

```sh
# Näytä suunnitellut luonnokset; ei tallenna mitään.
vendor/bin/drush php:script scripts/prepare_association_help.drush.php

# Luo/päivitä vain tämän skriptin omat julkaisemattomat tarkistuskopiot.
HELP_PAGES_APPLY=1 vendor/bin/drush php:script scripts/prepare_association_help.drush.php
```

Skripti ei muuta nykyistä `/ohje`-sivua, sen aliasta eikä valikkoa. Se tulostaa
luonnosten `/node/…`-osoitteet kirjautuneen ylläpitäjän tarkasteltaviksi.
Julkaistuksi muuttunutta tarkistuskopiota ei ylikirjoiteta. Luonnokset käyttävät
olemassa olevaa `page.field_body`-kenttää ja `formatted_text`-tekstimuotoa.
Tarvittavat HTML-lisäykset (ankkurit, navigaatio, koodilohkot ja koristeellisen
nuolen piilotus) säilyttävät HTML-suodatuksen ja muut tekstimuodon säännöt.
Samojen lisäysten lähde on `config/sync/filter.format.formatted_text.yml`.
Älä tuo koko tämän työpuun konfiguraatiota: siinä on muuta keskeneräistä työtä.

Teema liittää pienen `association-help`-tyylikirjaston vain näihin sisältöihin,
myös julkaisemattomassa esikatselussa. Sivun otsikon rivitys rajataan samalla
sivuluokalla. Uutta JavaScriptiä tai komponenttikehystä ei ole lisätty.

## Lähteet ja tarkistetut asiat

- Nykyinen julkinen `/ohje` on arkistoitu tiedostoon `original-ohje.html` vertailua
  varten. Se ei ole julkaistava runko. Tunnukset, oikeudet, ICS-tilaukset,
  WordPress-asennus, shortcode, Artcloudin varoitus ja varmuuskopiointi on säilytetty.
- Nykyinen sivu ilmoittaa testikäytöstä; ilmoitus on säilytetty. Tarkista tila
  vielä varsinaisena julkaisupäivänä.
- Ylläpitäjä vahvisti yhteystiedoksi nimen Jyri-Petteri Paloposki ja tarkoituksella
  obfuskoidun sähköpostin `etu.suku@vihreat.fi`. Älä korvaa sitä suoralla mailto-linkillä.
- Molemmat Discord-botit ovat käytettävissä ylläpidon kautta. Sivuille ei ole
  keksitty botin komentoja, kutsulinkkiä tai automaattista käyttöönottoa.
- `custom_access`-koodi antaa suoran emojärjestön tapahtumien ylläpitäjille oikeuden
  hallita jäsenyhdistyksen tapahtumia, kun suhde on määritetty. Tarkista tämän
  työpuun oikeusmuutosten ja emojärjestökentän käyttöönotto julkaistavasta versiosta.
  Ohje ei lupaa monitasoista periytymistä eikä oikeuksia kaikille piirin käyttäjille.
- `candidate_registration`-koodi sallii osallistumisen hallinnan ehdokkaan
  ylläpitäjille ja tapahtuman muokkaajille. Botti käyttää erikseen tunnistettua
  ehdokasliitosta ja suojattua osallistumisrajapintaa.
- Syötteen muodostajasta `/ohje/syote` tarkistettiin Turku `city=853`, Turun vihreät
  `organiser=110` ja Varsinais-Suomi `region=02`. Kaikki kolme canonical-domainin
  `https://tapahtumat.vihreat.fi/events.ics` syötettä palauttivat kelvollisen ICS:n
  ja tapahtumia. Tarkistushetken lukumäärät eivät ole sisältölupaus.
- Järjestäjän tunnus tarkoittaa virallista tunnusta, ei node-ID:tä. Nykyisessä
  yhdistyssivun upotusosoitteen View-konfiguraatiossa on vanha domain ja node-ID;
  ohje neuvoo käyttämään syötteen muodostajaa tämän sekaannuksen välttämiseksi.
  View'n korjaaminen on erillinen muutos.
- Vanha maakuntalinkin loppuun eksynyt `A` ja kaksinkertaisesti enkoodattu
  Tilastokeskus-linkki on poistettu. Tilalla ovat toimivat esimerkkisyötteet,
  syötteen muodostaja ja Tilastokeskuksen luokitusten pääsivu.

## Julkaisu myöhemmin, erillisen päätöksen jälkeen

1. Tarkista luonnokset oikeassa Drupal-esikatselussa ja tee alla kuvattu lyhyt
   käyttäjäarvio yhdistyksen tapahtumajärjestäjän kanssa.
2. Varmista testikäyttöilmoitus sekä emojärjestöoikeuksien saatavuus kohdeversiossa.
3. Varmuuskopioi nykyinen `/ohje`-sisältö. Julkaise tarkistetut käyttöohjeet polkuun
   `/kayttoohje` ennen aloitussivun linkkien vaihtamista.
4. Kopioi aloitussivun sisältö nykyiselle `/ohje`-sivulle ja muuta sen otsikoksi
   **Tapahtumakalenteri yhdistyksille**. Säilytä `/ohje`-alias ja olemassa oleva
   node-ID. Luonnossivulle ei tarvitse antaa samaa aliasta.
5. Muuta olemassa olevan valikkolinkin nimeksi **Yhdistyksille**; sen kohde säilyy
   `/ohje`. Älä lisää toista samansisältöistä navigaatiolinkkiä. Käyttöohjeisiin
   pääsee aloitussivun ja ohjeiden omien linkkien kautta.
6. Tyhjennä teeman välimuisti (`drush cr`). Tarkista H1, ankkurit, linkit ja sivun
   toimivuus kirjautumattomana. Tarkista myös ilman JavaScriptiä. Näitä julkaisu-
   ja valikkotoimia ei tehdä luonnosskriptillä.

## Tarkastukset

Katso `validation.md`: automatisoidut tulokset ja todetut rajat on erotettu
vielä tehtävästä aidon Drupal-ympäristön ja yhdistysjärjestäjän arvioinnista.
