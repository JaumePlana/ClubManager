# Estat del projecte

## Objectiu

Consultar l'agenda de partits de la FECAPA per al Club Hoquei Molins de Rei,
assignar Delegats i Taules segons la configuració del club i generar tant un
JSON com un missatge preparat per compartir.

## Fet fins ara

- `src/AgendaClient.php` consulta l'agenda de la FECAPA amb token SIDGAD i
  validació TLS, interpreta els partits i els filtra per club i per setmana
  (de dilluns a diumenge). Desa el token amb un marge de renovació a la memòria
  cau de WordPress i, fora de WordPress, a la instància del client. Si la
  consulta respon HTTP 401 o 403, invalida el token, en demana un de nou i ho
  prova una vegada més. Les capçaleres cURL reprodueixen les observades al HAR
  del navegador; després d'afegir-les, `php tests/test.php` ha tornat a
  funcionar. També identifica l'ID FECAPA a partir del nom del club configurat.
- El JSON inclou el resultat i els gols locals i visitants per separat. Els
  camps dels gols són `null` si el partit encara no s'ha jugat.
- Cada partit també inclou `id_competicio`, extret de l'últim component numèric
  de `param_game`; a les captures analitzades correspon unívocament al nom
  complet de la competició, inclòs el grup quan n'hi ha.
- La identificació d'equip afegeix categoria, edat, nivell, grup, lletra i
  `nom_equip_club`.
- `src/AssignadorPartits.php` assigna Delegats segons l'ordre de preferència,
  respecta una separació mínima de dues hores entre partits com a Delegat i
  proposa Taula als partits de casa. Per a Taula prioritza els delegats del
  mateix equip i després els d'altres equips que juguen a casa aquell dia,
  ordenats segons la proximitat horària. No assigna una persona a dues tasques
  al mateix partit o a la mateixa hora; si dues tasques a casa són en pistes
  diferents, exigeix 90 minuts entre els seus inicis. Si fa de Taula abans d'un
  partit fora com a Delegat, exigeix dues hores entre els inicis.
- `src/FormatadorMissatge.php` genera el text per compartir, agrupat en partits
  a casa i fora, ordenat per data i hora. Utilitza `nom_equip_club` tal com
  apareix al JSON i omet les seccions buides. Deixa dues línies en blanc entre
  les seccions presents. La configuració permet indicar quins noms es mostren
  com a «Delegada».
- `config.php` conté la configuració privada local del club i està exclòs de
  Git. `config_example.php` és la plantilla amb noms d'exemple; es copia com a
  `config.php` i s'emplena amb les dades pròpies.
- Els scripts de prova són a `tests/`: `tests/test.php` imprimeix el JSON i
  `tests/test_missatge.php` imprimeix el missatge formatat. Tots dos llegeixen
  `src/` i `config.php` des de l'arrel del projecte.

## Execució dels exemples

Des de l'arrel del projecte:

```sh
php tests/test.php
php tests/test_missatge.php
php tests/test_agenda.php
```

## Auditoria d'IDs per temporada

- L'agenda pública (`00_fecapa_agenda_1.php`) rep `id_temp`, però les consultes
  amb els valors 35–41 van retornar exactament el mateix conjunt de 12.255
  partits, del 20/02/2026 al 30/06/2027. Per tant, aquest endpoint no ha servit
  per obtenir les temporades històriques. Els resultats de totes set peticions
  tenien el mateix hash SHA-256.
- El HAR de `sidgad.cloud` mostra l'endpoint administratiu
  `77_games_list.php`, que rep `temp` (no `temp_id`) i `idclub`. Hi ha partits
  del Molins per a les temporades 35 (2023/24), 37 (2024/25), 39 (2025/26) i 41
  (2026/27).
- L'ID del Club Hoquei Molins de Rei és 657 a les quatre peticions i coincideix
  amb l'ID de l'agenda pública. Les files històriques no inclouen els IDs dels
  clubs rivals.
- El filtre de pistes conté 168 parelles ID–nom, idèntiques a les quatre
  temporades. Els 140 IDs no nuls observats a l'agenda pública coincideixen
  amb aquest filtre. Les files dels partits històrics només mostren el nom de
  la pista.
- La resposta administrativa no inclou cap ID de competició, només el nom. No
  s'ha pogut comprovar si els IDs de competició es reutilitzen entre temporades.
- El selector del HAR també mostra les temporades 29 (2020/21), 31 (2021/22) i
  33 (2022/23). Per cobrir sis temporades fins a 2026/27, els IDs visibles són
  31, 33, 35, 37, 39 i 41.

## Repositori Git i canvis locals

- El remot `origin` és `https://github.com/JaumePlana/ClubManager.git`, branca
  `master`.
- `config.php` i `exports/` (incloent-hi els HAR) són locals i estan ignorats.
- `tests/test_agenda.php` imprimeix els partits del club per a la setmana
  configurada al codi. Els altres scripts imprimeixen el JSON assignat i el
  missatge per compartir.

## Properes passes

1. Trobar una petició que retorni els IDs de competició per a les temporades
   anteriors; l'endpoint administratiu del HAR només retorna noms.
2. Si es volen auditar sis temporades completes, consultar també els IDs 31 i
   33 que apareixen al selector de `sidgad.cloud`.
3. Integrar el JSON i el missatge en un punt d'entrada per a WordPress. Fet: endpoint REST i shortcode documentats més avall.

## Integració WordPress (22/11/2026)

- Afegit `src/IntegracioWordPress.php`: carrega la configuració, obté i assigna els partits de la setmana, i exposa funcions per obtenir l'array o el JSON i el missatge formatat.
- Registrat el shortcode `[assignacio_delegats]` per mostrar el missatge de la setmana actual o d'una data indicada.
- Documentat l'ús des del tema fill a `README.md`. La configuració continua sent `config.php` local a l'arrel del projecte.
- L'auditoria històrica d'IDs de competició continua pendent: les notes i HAR disponibles no mostren encara cap resposta amb aquests IDs per les temporades anteriors.

- Aclariment de la integració: `assignacio-delegats` també és ara una ruta GET de l'API REST, amb `data` opcional i `content-type=text|json` (per defecte `text`). La data es valida estrictament com `yyyy-mm-dd`. La ruta retorna la setmana de dilluns a diumenge que conté la data.

## Absències de delegats

- Afegida la configuració opcional `delegats.absencies`, indexada per data `yyyy-mm-dd`, per llistar qui no està disponible aquell dia.
- L'assignador exclou les persones absents tant de les assignacions de Delegat com de Taula. La configuració `delegats` agrupa ara `equips`, `delegades` i `absencies`.
- Migrats el `config.php` local i `config_example.php` al nou esquema, preservant les preferències i noms locals. El client i el formatador llegeixen les dades del mapping `delegats`.

## Prototipus de mapatge WordPress

- Afegida la pantalla d'administració `Gestió Club → Mapatges FECAPA`, limitada a usuaris amb `gestio_agenda_club`.
- En mode de lectura carrega l'agenda i mostra seleccions per relacionar IDs FECAPA de temporada, competició i club amb registres locals.
- En confirmar, desa només els camps `fecapa_ID` buits, dins d'una transacció; rebutja mapatges conflictius o duplicats. No crea ni modifica partits ni toca `wp_chm_posts`.
- Aquest pas prepara els mapatges abans del prototipus de comparació i actualització de dates, gols i pistes dels partits existents.
- Afegit diagnòstic d'extensions PHP i configuració local a la pantalla d'administració. Els errors tècnics de l'agenda es registren al log PHP i no es retornen al públic per l'endpoint REST.
- La pantalla de mapatges requereix `gestio_agenda_club`; l'endpoint REST d'assignació de Delegats és públic.

## Prototipus d'actualització de partits

- Afegida `Gestió Club → Actualització de partits`, limitada a usuaris amb `gestio_agenda_club`.
- Compara els partits de la temporada FECAPA configurada amb els locals, identificant-los per competició i IDs FECAPA dels clubs local i visitant, més les lletres d'equip. Els partits no aparellats de manera única o amb mapatges incomplets queden fora de les actualitzacions i es mostren a la revisió.
- Mostra les diferències abans d'aplicar. En confirmar, desa data efectiva via `data_ajornament`, gols, `fecapa_pista_ID` i nom de pista dins d'una transacció; conserva `data` original i neteja `data_ajornament` si la data oficial torna a coincidir.
- L'export local `exports/Misc/chm_partits.sql` conté 103 files de la temporada local ID 6 i confirma que les competicions i clubs estan mapejats. No és un dump d'esquema.
- La primera revisió dins de WordPress encara queda pendent: cal confirmar quantes files s'aparellen i si els noms/IDs de pista de FECAPA encaixen amb les dades locals abans d'aplicar els canvis.
- Les pàgines de mapatges i actualització de partits s'agrupen al menú principal `Gestió Club`; ambdues continuen protegides per `gestio_agenda_club`.

## Auditoria puntual de noms i IDs FECAPA (10/12/2026)

- L'agenda de la temporada 2026/27 retorna per al Club Hoquei Molins de Rei les denominacions `CLUB HOQUEI MOLINS DE REI`, `CLUB HOQUEI MOLINS DE REI A A` i `CLUB HOQUEI MOLINS DE REI B B`, totes amb l'ID de club `657`. La pàgina de mapatges les normalitza i agrupa sota una sola denominació.
- El selector de clubs de FECAPA, revisat directament per l'usuari, també mostra IDs històrics diferenciats: `265` per `C.E. MOLINS DE REI`, `519` per `MOLINS DE REI 2015, CLUB ESPORTIU` i `657` per `CLUB HOQUEI MOLINS`. L'agenda actual només té partits de l'ID `657`; no s'han de tractar els IDs 265 i 519 com a partits actuals de CHM.
- Noms relacionats amb Sagrera observats a l'agenda: `CPI LA SAGRERA` (`398`), `CP CONGRES` / Congrés-La Sagrera es Mou (`246`), `CE SAGRERENC` (`724`) i `CHAM MARISTES-SAGRERENC` (`231`). `MARISTES SANT JOAN` té l'ID `285`.
- L'agenda retorna també `CLUB HOQUEI ARENYS DE MAR` amb l'ID `231`, el mateix que `CHAM MARISTES-SAGRERENC`; `CE ARENYS DE MUNT` retorna `232`. Aquesta coincidència entre noms diferents s'ha de verificar abans d'usar-la per a un mapatge automàtic.
- Els IDs anteriors són IDs de club dels camps de l'agenda, compartits per les variants d'equip A/B; no són identificadors individuals de cada equip.
- La pantalla de mapatges permet carregar els rivals del Molins o ampliar la llista a tots els clubs que apareixen almenys en una fila de l'agenda retornada per FECAPA. La dada es deriva dels partits (no d'un catàleg mestre independent) i en la consulta del 10/12/2026 hi havia 129 IDs de club únics; els clubs sense partits publicats no es poden incloure amb aquesta font.
