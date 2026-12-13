# ng_backup — plan

Een webgebaseerde, versleutelde backup- en restore-app voor Nextcloud 32–35, bedoeld voor MKB
zonder eigen IT-afdeling en voor gehoste Nextcloud zonder SSH. occ-commando's onder `backup:`.

Opgesteld 2026-10-01, na de evaluatie van nextcloud/backup op NC34 (zie onderaan).

## 1. Uitgangspunten

1. **Werkt zonder shell.** Geen `pg_dump`, `mysqldump`, rclone, rsync, tar of extra PHP-extensies.
   Alleen wat Nextcloud zelf meelevert (files_external-opslagklassen, AWS-SDK, phpseclib, sabre,
   Doctrine/DBAL, sodium).
2. **Werkt op elke variant:** AIO, losse installatie (Docker, bare metal, snap) én gehoste
   Nextcloud zonder SSH. Juist gehoste gebruikers hebben er het meeste aan; alles wat alleen met
   shell kan, is hooguit een optionele versnelling.
3. **Backuplocaties zijn tussentijds niet gekoppeld.** Geen mount in Files, geen open verbinding
   buiten een run; de locatie is voor gebruikers onzichtbaar.
4. **Restore is een hoofdfunctie, geen bijzaak.** Alles wat via occ kan, kan ook via de webinterface.
5. **Nooit een instantie achterlaten in onderhoudsmodus.** Backups draaien zonder onderhoudsmodus;
   waar die toch nodig is (volledige restore), altijd met gegarandeerd herstel.
6. **Hervatbaar.** Gehoste omgevingen hebben korte PHP-tijdslimieten en 512 MB geheugen: elk werk
   gebeurt in kleine, hervatbare stappen met checkpoints. Geheugengebruik onafhankelijk van datagrootte.
7. **Streamend van bron naar doel, zonder lokale tussenkopie.** Lezen → opdelen → comprimeren →
   versleutelen → uploaden gebeurt als één doorlopende stroom; restore andersom (downloaden →
   ontsleutelen → uitpakken → wegschrijven). Er is nooit een lokaal backupbestand of een tweede
   kopie van de data nodig; de lokale schijf hoeft hooguit ruimte te hebben voor één pack in
   aanbouw (~32 MB, instelbaar), en ook dat bij voorkeur in het geheugen.
8. **Alleen wat nodig is.** Data, database en config, geen Nextcloud-code en geen apps uit de store
   (die zijn opnieuw te installeren; de lijst met apps en versies gaat wel mee).
9. **Aantoonbaar betrouwbaar.** Elke release draait in CI een volledige backup→restore-rondgang op
   NC32–35 × SQLite/MySQL/PostgreSQL.

## 2. Wat de app doet (functioneel)

| Functie | Fase |
|---|---|
| Geplande backups (dagelijks/wekelijks, tijdvenster) en handmatig starten | 1 |
| Versleuteling, altijd aan, met herstelsleutel om te downloaden | 1 |
| Opslag via files_external (S3, SFTP, WebDAV, lokaal pad), aangestuurd door ng_backup, zonder koppeling of share | 1 |
| FTP(S), SMB, Swift; NFS/rclone via gateway (zie 3.5) | 2 |
| Append-only-modus en advies voor object lock (bescherming tegen ransomware) | 1 |
| Restore van één bestand of map, per gebruiker, naar elk herstelpunt | 1 |
| Backup en restore per gebruiker via user_migration (bestanden, agenda, contacten, Deck, Mail-instellingen, profiel, prullenbak, ...) | 2 |
| Volledige restore (disaster recovery) op een verse installatie | 2 |
| Volledige restore in-place op de bestaande instantie | 3 (onderzoeken) |
| Bewaarbeleid (bijv. 7 dagelijks, 4 wekelijks, 6 maandelijks) | 1 |
| Verificatie: periodiek checksums controleren, steekproef-restore | 2 |
| Meldingen bij mislukken of te oude backup (Nextcloud-notificatie + e-mail), setup-check in Beheer | 1 |
| Differentiële/incrementele backups met deduplicatie | 1 (zit in het formaat) |

## 3. Architectuur

### 3.1 Backupformaat

Content-addressed opslag, vergelijkbaar met restic/borg, zodat incrementeel en deduplicatie vanzelf gaan:

- **Blobs:** bestandsinhoud in stukken van max. 4–8 MB, geïdentificeerd met een hash (BLAKE2b via sodium)
  van de *onversleutelde* inhoud met een geheime sleutel (keyed hash, zodat de hash niets verraadt).
  Een blob die al op de opslag staat, wordt niet opnieuw geüpload.
- **Packs:** blobs worden gebundeld tot packbestanden van ~32 MB (minder kleine objecten op S3/SFTP).
- **Snapshot-manifest:** per herstelpunt een versleuteld manifest: tijdstip, NC-versie, app-lijst met
  versies, databasetype, en per gebruiker/map de boom met bestanden → blobs, plus de database-dump.
- **Index:** welke blob in welk pack zit, zodat restore van één bestand alleen de nodige packs ophaalt.

**Datastroom zonder tussenopslag:**

- *Backup:* bestand lezen als stream → blobs van 4–8 MB → elke blob gecomprimeerd (zstd als
  beschikbaar, anders gzip via zlib) en versleuteld in het geheugen → toegevoegd aan het pack in
  aanbouw. Een vol pack (~32 MB) wordt direct geüpload (bij S3 als multipart-onderdeel, bij
  SFTP/WebDAV als stream) en daarna uit het geheugen verwijderd. Piekgebruik: één blob + één pack,
  ongeacht de grootte van de backup.
- *Database:* de dump gaat tabel voor tabel als stream door dezelfde pijplijn; er komt nooit een
  dumpbestand op schijf.
- *Restore:* alleen de benodigde packs worden opgehaald, per blob ontsleuteld en gecontroleerd
  (AEAD) en direct naar het doelbestand geschreven. Een groot bestand terugzetten kost dus geen
  dubbele ruimte; een half teruggezet bestand wordt eerst als tijdelijk bestand naast het doel
  geschreven en pas na volledige controle op zijn plek gezet (alleen dát ene bestand dubbel).
- *Volledige restore van de database:* rijen worden in batches uit de stroom geïmporteerd.
- Als het geheugen te krap is voor een pack in aanbouw, kan dat naar een tijdelijk bestand
  (instelbaar), maar nooit meer dan één pack tegelijk.

Waarom niet zip/tar per backup: daarmee is één bestand of één gebruiker terugzetten traag (alles
uitpakken) en kost elke backup weer de volle ruimte. Dat was precies het probleem bij nextcloud/backup.

### 3.2 Versleuteling

- libsodium **secretstream (XChaCha20-Poly1305)**: streamend, dus het geheugen blijft klein, ongeacht de grootte.
- Een willekeurige **hoofdsleutel** per backup-repository; die wordt versleuteld opgeslagen met een
  sleutel afgeleid van een **wachtwoordzin** (Argon2id, `sodium_crypto_pwhash`).
- **Herstelkit** (wachtwoordzin-hint, versleutelde hoofdsleutel, repository-ID; als tekst/PDF + QR,
  te downloaden bij inrichten). Zonder die kit is een backup na verlies van de server onbruikbaar.
- **Verplichte bevestiging door de beheerder** voordat de eerste backup draait (en opnieuw bij een
  nieuwe sleutel):
  1. de kit downloaden (de knop verder blijft uit tot de download is gestart);
  2. een vinkje: *"Ik heb de herstelkit gedownload en veilig opgeslagen, buiten deze server. Ik
     begrijp dat het zorgvuldig bewaren van deze sleutels mijn eigen verantwoordelijkheid is en dat
     backups zonder deze sleutels niet te herstellen zijn."*;
  3. pas dan wordt de knop *"Yes, I confirm"* actief; klikken bevestigt en start de inrichting.
  Wie, wanneer en welke sleutelversie bevestigd is, wordt vastgelegd (audit log + instellingenpagina).
- De herstelkit kan op verzoek ook versleuteld naar het e-mailadres van de beheerder worden
  gestuurd, als extra kopie; dit vervangt de bevestiging niet.
- De sleutel staat **niet onversleuteld in de database**; de database gaat zelf ook mee in de backup.
- Integriteit: elk object is geauthenticeerd (AEAD); manifesten verwijzen met hashes naar hun inhoud.

### 3.3 Database-dump zonder externe tools

- **Schema:** via Nextcloud's eigen `SchemaEncoder`/Doctrine-schema-export (zoals `occ db:export-schema`).
- **Data:** per tabel in batches (bijv. 5.000 rijen, gesorteerd op primaire sleutel) via `IDBConnection`,
  weggeschreven als regels JSON met type-informatie, gestreamd door de versleuteling heen. Dit is
  hetzelfde principe als `occ db:convert-type`, dat ook rijen tussen databases kopieert.
- **Consistentie:** de dump draait binnen één transactie met `REPEATABLE READ` (PostgreSQL/MySQL),
  zodat de snapshot consistent is zonder onderhoudsmodus. Voor SQLite: een kopie van het bestand.
- **Restore:** werkt ook naar een ander databasetype (bijv. van MySQL naar PostgreSQL bij verhuizen).
- Grote tabellen die opnieuw op te bouwen zijn (bijv. `filecache` van externe opslag, previews,
  zoekindexen) zijn instelbaar uit te sluiten.

### 3.4 Bestanden

- Gelezen via de Nextcloud Files-API / opslaglaag (zodat ook object storage als primaire opslag
  werkt), niet rechtstreeks uit de datamap.
- Bron van wijzigingen: `filecache` (mtime, etag, size), zodat een incrementele run niet alle
  bestanden opnieuw hoeft te lezen.
- Externe opslag gaat standaard **niet** mee (instelbaar per koppeling).
- Server-side encryptie van Nextcloud: bestanden worden ontsleuteld gelezen en in de backup
  opnieuw versleuteld; documenteren dat de master key dan ook in de herstelkit moet.

### 3.5 Opslagdoelen

**files_external is een vereiste; ng_backup stuurt het aan, zonder koppeling.** De meegeleverde
app files_external heeft alle verbindingscode al: backends voor S3, SFTP, FTP, SMB, Swift en
WebDAV, met hun inlogmethoden (wachtwoord, SFTP-sleutel, enz.) en de beschrijving van hun
instellingenvelden. ng_backup bouwt daar niets van na, maar gebruikt files_external zoals het zichzelf
gebruikt (in NC34 nagekeken):

1. `BackendService::getAvailableBackends()` levert de beschikbare backends en hun parameters; het
   instellingenformulier van ng_backup wordt daaruit **automatisch opgebouwd** (zelfde velden en
   validatie als in files_external, ook voor backends die later bijkomen).
2. Bij een run maakt ng_backup een **niet-opgeslagen** `StorageConfig`, laat backend en
   inlogmethode hun `manipulateStorageConfig()` doen, en maakt de opslag aan met
   `new $storageClass($options)`, precies zoals `ConfigAdapter::constructStorage()` dat doet.
3. Na de run wordt het object vrijgegeven; er blijft geen verbinding open.

**Waarom geen (verborgen) koppeling in files_external:** een globale koppeling zonder toegewezen
gebruikers of groepen geldt in files_external juist voor **alle** gebruikers. Een verborgen
koppeling zou een aparte groep of systeemgebruiker vereisen; één verkeerde groepswijziging en
de backups zijn zichtbaar en wijzigbaar in Files. Met de werkwijze hierboven bestaat de
backuplocatie nergens als koppeling of share:

- niet zichtbaar in Files, niet gescand, niet deelbaar, ook niet voor beheerders;
- geen verbinding buiten een run ("tussentijds niet gemount");
- instellingen en inloggegevens in de eigen tabellen van ng_backup, versleuteld met `ICrypto`.

**Installatie en instellingen van files_external:**
- files_external is een meegeleverde app (`core/shipped.json`): aanwezig in elke reguliere
  installatie, standaard **uitgeschakeld**. ng_backup **verandert de status niet**: staat het uit,
  dan blijft het uit en laadt ng_backup alleen de klassen (in fase 0 getest: werkt); staat het
  aan omdat de beheerder het zelf gebruikt, dan blijft het aan. Uit is hier juist goed:
  onzichtbaarheid van de backuplocatie beperkt wat ransomware of een overgenomen account kan zien.
  Laden van een uitgeschakelde app gaat via interne API → in de adapter, met CI per NC-versie.
  Ontbreekt files_external helemaal (aangepaste installatie), dan alleen de eigen doelen.
- Gebruikers hoeven files_external niet te zien: "gebruikers mogen externe opslag koppelen" kan
  uit blijven en er hoeven geen koppelingen te bestaan. ng_backup controleert dat en waarschuwt
  als gebruikers zelf externe opslag mogen koppelen (geen vereiste, wel een tip).
- Dunne eigen adapter (`IBackend`: put/get/list/delete/stat met streams) bovenop de opslagobjecten
  van files_external, omdat dit interne klassen zijn: wijzigingen tussen NC-versies op één plek
  opvangen, met CI op elke versie. Een eigen implementatie alleen waar files_external tekortschiet
  (bijv. S3 multipart met object lock).

| Doel | Via | Opmerking |
|---|---|---|
| S3 en compatibel (incl. MinIO, Wasabi, Hetzner Object Storage) | files_external `AmazonS3` of eigen adapter op `aws/aws-sdk-php` (core) | voorkeursdoel, object lock mogelijk |
| SFTP | files_external `SFTP` (phpseclib) | sleutel of wachtwoord |
| FTP(S) | files_external `FTP` | |
| SMB/CIFS | files_external `SMB` (icewind/smb) | vereist libsmbclient of `smbclient` op de server; op hosted vaak niet beschikbaar → melden bij instellen |
| WebDAV (ook een andere Nextcloud) | core DAV-opslag | |
| Swift | files_external `Swift` | |
| NFS | alleen als lokaal pad | NFS kan PHP niet zelf aanspreken; vereist een koppeling op OS-niveau, wat botst met "tussentijds niet gemount". Advies: NFS-doel via een SFTP/S3-gateway, of een systemd-automount die de beheerder buiten de app regelt. Op hosted niet mogelijk. |
| rclone | niet rechtstreeks | rclone is een los programma (shell nodig). Alternatief: `rclone serve sftp/webdav/s3` op de doelmachine en ng_backup daarheen laten schrijven; daarmee komen alle rclone-doelen beschikbaar zonder binary op de Nextcloud-server. |

**Bescherming van de backups zelf (ransomware, gehackte server):** de Nextcloud-server heeft
noodzakelijk schrijfrechten op het doel; wie de server overneemt, kan dus ook backups wissen.
Daarom:
- aanbevolen inrichting per doel documenteren: S3 met **versioning + object lock** en een sleutel
  zonder delete-recht; SFTP met een chroot-gebruiker zonder shell; bij voorkeur een doel dat niet
  op hetzelfde netwerk staat;
- **append-only-modus** als optie: ng_backup verwijdert dan zelf niets; opruimen (bewaarbeleid)
  gebeurt via een levenscyclusregel op het doel of via een aparte, handmatig gestarte run met
  andere inloggegevens;
- meerdere doelen tegelijk (3-2-1), elk met eigen inloggegevens.

### 3.6 Uitvoering: hervatbare jobs

- Eén `TimedJob` start een run binnen het ingestelde tijdvenster; het werk zelf is een
  **toestandsmachine** (dump DB → verzamel bestanden → upload → manifest → opruimen) waarvan elke stap
  in delen van ~20–30 seconden draait en zijn voortgang opslaat (eigen tabel `ng_backup_runs`).
- Werkt met system cron, webcron én AJAX-cron (dan trager, wel betrouwbaar). Bij system cron kan
  `occ backup:run` ook in één keer doorlopen.
- **Lock** per repository (`ILockingProvider` + heartbeat), zodat twee runs nooit tegelijk schrijven;
  een verlopen lock (crash) wordt na een time-out netjes vrijgegeven.
- Een afgebroken run wordt de volgende keer **hervat**, niet opnieuw begonnen.

### 3.7 Onderhoudsmodus en volledige restore

- **Backup:** nooit onderhoudsmodus (consistentie via DB-transactie, zie 3.3).
- **Volledige restore, fase 2 (disaster recovery):** op een **verse** Nextcloud met dezelfde
  hoofdversie: ng_backup installeren → herstelkit invoeren → opslagdoel koppelen → herstelpunt
  kiezen → restore. Database wordt vervangen, bestanden teruggezet, de app-lijst wordt getoond om
  apps opnieuw te installeren. Hier is onderhoudsmodus niet nodig omdat er nog niets in gebruik is.
- **Volledige restore in-place, fase 3:** lastig, omdat de app dan de database vervangt waarop hij
  zelf draait en de webinterface in onderhoudsmodus niet bereikbaar is. Te onderzoeken: een eigen
  "restore-modus" (middleware die alleen de beheerder en de restore-endpoints doorlaat) in plaats
  van onderhoudsmodus. Altijd met `try/finally` en een watchdog die de modus na een time-out opheft.

### 3.8 Backup en restore per gebruiker: via user_migration

In plaats van zelf te bepalen welke gegevens van een gebruiker meegaan, hergebruiken we
**user_migration** (officiële Nextcloud-app, actief onderhouden, NC29–36; draait ook op onze eigen productie-instantie).
Die app werkt met *migrators* die andere apps zelf aanleveren. Op onze productie-instantie zijn dat er al:
calendar, dav (agenda's en contactpersonen), deck, files_trashbin, mail, settings (profiel,
account, app-instellingen) en de bestanden zelf. Elke app die later een migrator toevoegt, gaat
automatisch mee.

**Koppeling:** user_migration schrijft normaal een zip naar de map van de gebruiker, via de
publieke interface `OCP\UserMigration\IExportDestination`. ng_backup levert een **eigen
`IExportDestination`** die alles direct in de versleutelde, ontdubbelde backupstroom zet (geen
zip, geen kopie in de map van de gebruiker, geen dubbele ruimte), en een **eigen `IImportSource`**
die bij restore uit een herstelpunt leest. Het aansturen gaat via `UserMigrationService::export()`
/ `import()` van user_migration.

- `copyFolder()` krijgt een `Folder` mee: daar gebruiken we etag/mtime uit de filecache, zodat
  ongewijzigde bestanden niet opnieuw gelezen of gehasht worden (incrementeel blijft goedkoop).
- Dezelfde migrators zorgen dat een gebruiker ook naar **een andere Nextcloud** kan worden
  teruggezet (verhuizen), omdat het formaat app-onafhankelijk is.
- Een gebruikersbackup en de volledige backup delen dezelfde blobs; dubbel opslaan kost niets.

**Afhankelijkheid en risico's (uitzoeken in fase 0):**
- `UserMigrationService` is een interne klasse van user_migration (geen publieke API); net als bij
  files_external via een eigen adapter, met CI op elke NC-versie. Zonder user_migration valt alleen
  de gebruikersbackup weg; de volledige backup werkt dan nog.
- **Restore over een bestaande gebruiker** is in fase 0 getest en niet schoon (contacten dubbel,
  extra `migrated-*`-agenda's). Daarom twee keuzes in de restore-wizard, nooit importeren over
  een bestaand account heen:
  1. **Vervangen:** eerst automatisch een veiligheidsexport van de huidige stand naar de
     repository, dan het account verwijderen, dan uit de backup opnieuw aanmaken.
  2. **Naast het bestaande account:** de backup terugzetten in een nieuw account
     `<gebruiker>-bak` (of `<gebruiker>-<datum>`), zodat de beheerder kan vergelijken en gericht
     overzetten. (Een gebruikers-id hernoemen kan Nextcloud niet; daarom krijgt de *backup* de
     nieuwe naam, niet het bestaande account.)
- Agenda's en adresboeken komen terug als `migrated-*` met nieuwe URI's: clients synchroniseren
  opnieuw, delen van die agenda's moeten opnieuw. In de wizard vermelden.
- **Versies en prullenbak gaan mee:** de FilesMigrator exporteert ook `files_versions` van de
  gebruiker, de trashbin-migrator de prullenbak. Alleen bestanden in de eigen opslag van de
  gebruiker; externe opslag en groepsmappen niet (die gaan wel mee in de volledige backup).
- Een terugzetting per bestand of map blijft via de eigen bestandsboom gaan (sneller, geen migrators nodig).

Niet alle apps hebben een migrator (bijv. Talk-gesprekken); in de restore-wizard tonen welke
onderdelen wel en niet terugkomen, op basis van de geregistreerde migrators.

## 4. Webinterface

- **Beheer → Backup:** status (laatste geslaagde backup, volgende run, opslaggebruik), opslagdoelen,
  schema, bewaarbeleid, uitsluitingen, sleutelbeheer (herstelkit opnieuw downloaden na wachtwoordcontrole).
- **Herstelpunten:** lijst met datum, grootte, status van verificatie; per herstelpunt bladeren door
  gebruikers en mappen, bestanden of mappen terugzetten (naar de oorspronkelijke plek of naar een
  map "Teruggezet <datum>").
- **Restore-wizard** voor één gebruiker en (fase 2) voor een volledige restore op een verse installatie.
- **Voortgang** van lopende runs, met logboek; bij fouten een duidelijke melding en wat te doen.
- **Gebruikers zelf** (optioneel, fase 3): eigen bestanden terugzetten vanuit de Files-app, zoals bij versies.

## 5. occ-commando's (`backup:`)

| Commando | Doel |
|---|---|
| `backup:status` | laatste runs, status per opslagdoel |
| `backup:run [--target=] [--full]` | backup nu draaien (doorlopend, voor system cron/handmatig) |
| `backup:list [--target=]` | herstelpunten |
| `backup:verify <snapshot> [--deep]` | checksums controleren, optioneel alles ontsleutelen |
| `backup:restore:file <snapshot> <user> <pad> [--to=]` | bestand/map terugzetten |
| `backup:user:restore <snapshot> <user> [--to-user=]` | gebruiker terugzetten via user_migration (fase 2) |
| `backup:restore:full <snapshot>` | volledige restore (fase 2, verse installatie) |
| `backup:target:add/list/remove/test` | opslagdoelen beheren en testen |
| `backup:key:export / import` | herstelkit |
| `backup:prune [--dry-run]` | bewaarbeleid toepassen |

**Let op:** nextcloud/backup gebruikt ook het voorvoegsel `backup:` (o.a. `backup:point:*`).
Als beide apps tegelijk aan staan, botsen commando's met dezelfde naam. Onze namen overlappen
niet met de hunne, maar bij installatie waarschuwen als `backup` ook actief is.

## 6. Kwaliteit en tests

- PHPUnit-unittests voor formaat, versleuteling, chunking, toestandsmachine, bewaarbeleid.
- Integratietests met echte databases: dump→restore→vergelijk (rij-voor-rij) op SQLite, MySQL/MariaDB, PostgreSQL.
- **End-to-end in CI:** NC32–35 opzetten, testdata (gebruikers, bestanden, agenda, contacten),
  backup naar MinIO (S3) en SFTP-container, data beschadigen, restore, alles vergelijken.
- Foutinjectie: crash halverwege een run/restore → instantie nooit in onderhoudsmodus, run hervat.
- Geheugen- en schijftest: backup én restore van 20 GB data binnen `memory_limit=256M` op een
  machine met minder dan 1 GB vrije tijdelijke ruimte (tmpfs met limiet); meten dat er nooit meer
  dan één pack lokaal staat.
- Psalm (niveau streng) tegen `nextcloud/ocp` van elke ondersteunde versie; geen private `OC\`-klassen.
- Code review per PR, zoals bij occweb.

## 7. Fasering en inschatting

| Fase | Inhoud | Indicatie |
|---|---|---|
| 0 | Onderzoek/prototype: formaat, secretstream, DB-dump via DBAL, S3/SFTP via files_external-klassen, eigen IExportDestination voor user_migration; meten op hosted-achtige limieten | 1–2 weken |
| 1 (MVP) | Geplande, versleutelde, incrementele backups naar lokaal/S3/SFTP/WebDAV; restore van bestanden/mappen via web en occ; bewaarbeleid; meldingen; CI-rondgang | 4–6 weken |
| 2 | Backup/restore per gebruiker via user_migration, volledige restore op verse installatie, FTP/SMB, verificatie | 3–4 weken |
| 3 | In-place volledige restore (restore-modus), zelfbediening voor gebruikers, extra doelen | open |

Release in de app store pas na fase 1 en een periode van eigen gebruik op onze productie-instantie (net als occweb):
een backup-app die niet betrouwbaar is, is erger dan geen backup-app.

## 8. Besluiten (2026-10-01)

1. **Doelgroep:** alle varianten: AIO, losse installaties én gehoste Nextcloud zonder SSH.
2. **Licentie:** AGPL-3.0-or-later.
3. **Repository:** eigen Gitea + GitHub (dillardblom), zoals occweb.
4. **Naam:** "NG Backup", app-id `ng_backup`, occ-voorvoegsel `backup:`.
5. **Herstelkit:** verplicht downloaden + expliciete bevestiging door de beheerder (vinkje +
   "Yes, I confirm"), zie 3.2; versleuteld per e-mail als optionele extra kopie.
6. **Opslag:** files_external wordt door ng_backup aangestuurd zonder koppeling of (verborgen)
   share; de app-status blijft zoals de beheerder hem had (uit blijft uit), zie 3.5.
7. **Restore per gebruiker:** nooit over een bestaand account heen; óf vervangen (veiligheids-
   export, verwijderen, opnieuw aanmaken), óf terugzetten als `<gebruiker>-bak`, zie 3.8.
8. **Fase 0 afgerond (2026-10-01),** resultaten in `spikes/RESULTS.md`.

## 9. Releases en versies (besluit 2026-10-02)

| Versie | Betekenis |
|---|---|
| 0.1.0-alpha.N | publiek; meetesten gewaardeerd op een kopie van productie (dev, test, staging) |
| 0.9.0-beta.N | mag meedraaien op productie, naast de reguliere backup; volledige restore aanwezig en getest |
| 1.0.0-rc.N | releasekandidaten, alleen bugfixes |
| 1.0.0 | stabiel: vervanging van de reguliere backup, noodherstel bewezen |
| 1.2.0 e.v. | functies van fase 2 (restore per gebruiker, FTP/SMB, verificatie, ...) |

Volgorde: fase 1 grondig testen, reviewen en debuggen; dan nadenken over 0.1.0-alpha.1. Een
minimale volledige restore (`occ backup:restore:full` op een verse installatie) komt vóór de beta.

**Roadmap-indeling fase 2 (besluit 2026-10-05):** naar v1.2.0 toewerken met in fase 2:
1. `backup:restore:full` (disaster recovery, verse installatie) — **klaar** (2026-10-05)
2. FTP/SMB-ondersteuning — **klaar** (2026-10-06): beide liepen al via files_external's generieke
   adapter zonder enige ng_backup-code; alleen testdekking toegevoegd
   (`tests/integration/targets-matrix.sh`) + bevindingen in README ("Storage backend experiences").
   SMB vereist de `smbclient` PECL-extensie (niet standaard in de Nextcloud-image, in CI nu
   on-the-fly gebouwd). NFS is geen eigen backend: lokaal mounten + `local`-backend erop richten.
3. Verificatie/checksum-audit-commando — **klaar** (2026-10-05)
4. Retentie/prune voor user-exports — **klaar** (2026-10-06): `occ backup:retention --user-last=N`
   (standaard 3, per installatie, net als de bestaande snapshot-policy), toegepast door
   `occ backup:prune` (geen prullenbak voor user-exports, in tegenstelling tot snapshots — on-demand,
   niet het primaire vangnet).
5. Automatische user-export in het reguliere schema — **naar backlog** (niet voor deze release; on-demand blijft)
9. SMB-roundtrip (protocol, niet een specifieke server) — **klaar** (2026-10-06): CI-matrix, 2 GB-roundtrip en
   user-export via SMB; NFS via de OMV-share getest (`local`-backend op een gemounte share, 2026-10-06)
10. `backup:user:restore` zonder user_migration: vraagt om toestemming om de app te installeren en te activeren (of
   `--install-user-migration`) — **klaar** (2026-10-06); waarschuwing over de settings-allowlist — **klaar**;
   agenda/contacten bij migratie naar een server zonder die gebruiker — **getest** (2026-10-06, naar `migrated-personal`/`migrated-contacts`)
    Backlog: (a) de originele weergavenaam herstellen (het label uit de export is niet getest als
    weergavenaam); (b) de interne `migrated-`-naam hernoemen (vereist directe databasewijziging, niet voor de beta).

**Backlog uit de pre-beta review (2026-10-07)** — geen belemmering voor 0.9.0-beta of 1.0.0, staat
in README "Known limitations":
1. Geheugen bij grote instanties (>1 TB, miljoenen bestanden): blob-index, prune-set, browse van een
   snapshot in de web-UI, `trashExtras` bij restore en het manifest van een user-export staan volledig
   in het geheugen; streaming/paginering nodig.
2. Twee servers op één locatie: catalogus kan breken (generatie overschreven, of anchor >200 generaties
   achter). Docs-waarschuwing staat er; mogelijk later een echte put-if-absent per backend.
3. Sleutelrotatie: een slot verwijderen trekt geen toegang in (master-key blijft gelijk).
   **Planning (besluit 2026-12-12):** sleutelrotatie in 1.4.0; zelf terugzetten door gebruikers en
   externe opslag in 1.5.0. Eerste idee voor 1.4.0: een nieuwe datasleutel, hash-sleutel blijft (geen
   volledige herupload), oude sleutels in een sleutelring achter de nieuwe master. **Let op (review):**
   dan hergebruiken nieuwe herstelpunten de blobs van ongewijzigde bestanden, versleuteld met de oude
   sleutel: een oud kit leest die inhoud dus nog, ook na het uitfaseren van oude herstelpunten. Echt
   intrekken vraagt opnieuw versleutelen van alle blobs die nog in gebruik zijn (dagen bij 1 TB; kan
   niet op append-only/object lock), of een nieuwe hash-sleutel (volledige herupload). Een kopie van de
   locatie die de vertrokken beheerder al had, blijft met het oude kit leesbaar. Gebruiker kijkt er
   2026-12-13 met fris hoofd naar.
   **Ontwerp (2026-12-13):** het echte probleem is dat elke passphrase-houder de volledige
   master-key kan ontsluiten; wie hem heeft gehad, houdt hem. Twee bouwstenen, beide kandidaat:
   (a) **Gedeelde herstelsleutel** (secret sharing, bijv. 2 van 3): niemand heeft de sleutel alleen;
   bij vertrek nieuwe delen uitgeven voor dezelfde sleutel, oude delen zijn dan waardeloos. Geen
   herversleuteling, geen externe dienst, werkt ook na een ramp; vier-ogenprincipe bij herstel.
   Eenmalige overstap: bestaande installaties hebben de hele sleutel al uitgedeeld.
   (b) **Herversleutelen op de achtergrond**: nodig als iemand de echte sleutel wél heeft gezien
   (na een noodherstel, of root op de server, waar de sleutel voor de nachtelijke back-up staat).
   Zwaar bij 10-50 TB; kan niet op append-only/object lock.
   **Indeling (besluit 2026-12-13, vervangt de planning hierboven):**
   - **1.4.0:** zelf terugzetten door gebruikers (Later 9), externe opslag en object storage (Later 10),
     snelheid over een lange lijn en SFTP-restore (1.1.0 punt 3 en 13/14, test 2026-12-12).
   - **1.5.0:** hele server terugzetten vanuit de webinterface, eigen uitsluitingen, automatische
     export per gebruiker (Later 12).
   - **2.0.0:** (a) gedeelde herstelsleutel, (b) herversleutelen op de achtergrond, en de sleutel niet
     op de locatie (Later 11). Bij (a) is het een **keuze van de klant**: de huidige methode (één
     passphrase opent alles; past bij kleine installaties met één beheerder) of de nieuwe (twee of meer
     delen nodig: veiliger, maar een DR vraagt dan twee mensen).
   - **Later:** geheugen bij zeer grote installaties, wachtwoorden niet op de opdrachtregel, rollback
     herkennen bij DR, twee servers op één locatie, kleine punten (packs zonder index, tijdelijke
     restorebestanden in de prullenbak, weergavenaam bij user-restore, app die zijn tabel later maakt,
     `custom_apps`).
   **Idee, geen plan:** een sleuteldienst (sleutel alleen in een aparte dienst, persoonlijke toegang
   die wordt ingetrokken). Bezwaren (gebruiker): afhankelijk van een externe dienst, een groot doelwit
   voor aanvallers, en grote aansprakelijkheid en risico voor Ensembia als die het host.
   **Roadmap (besluit 2026-12-12):** echte sleutelrotatie bij een vertrekkende beheerder: nieuwe
   master-key voor nieuwe back-ups, oude herstelpunten opnieuw versleutelen of laten uitfaseren.
   Ook op de roadmap (2026-12-12): eigen uitsluitingen per installatie (aanleiding: tijdelijke
   werkmap `libprep-tmp` in de datamap van nc01 gaf elke nacht "1 unreadable").
4. Rollback vóór DR niet detecteerbaar: referentie-generatie en -hash in de kit opnemen of tonen.
5. Kit-velden buiten `wrapped_key` (o.a. `delete_delay_days`) zijn niet geauthenticeerd; nu alleen getoond.
6. Repository-id in de AD van objecten (formaatwijziging).
7. Wachtwoorden van locaties via `--option-file` of omgevingsvariabele i.p.v. de commandoregel.
8. Tijdelijke restore-bestanden niet via de Files-API verwijderen (komen nu in de prullenbak).
9. DB-restore in foreign-key-volgorde (cascades).
10. Packs zonder index (index-upload mislukt) opruimen.
11. `backup:restore:full` in onderhoudsmodus en hervatbaar maken; nu: opnieuw draaien met `--force`.
12. Config/rename op FTP/SMB-servers die geen rename over een bestaand bestand toestaan.

**Plan richting 1.0.0 en 1.1.0 (besluit 2026-10-15/16):**
- **1.0.0-rc.1:** wat nu op `polish` staat (snelle S3-verify en snapshot-commit, kortere runlijst,
  duur met dagen, job bij elke cron-run, deflate-test, feedbackformulier, datums in de locale van
  de gebruiker, wachtwoordzin min. 16 tekens). Geen nieuwe functies meer.
- **Vóór 1.0.0 (verplicht):** volledige restore met kit op een tweede server (PVE02), alleen lezend
  of op een kopie van de locatie; plus een user-restore. Zonder geslaagde test geen 1.0.0.
- **1.0.0 (besluit 2026-10-18):** alleen betrouwbaarheid. rc2 uitgebracht; slaagt de grote
  DR-test op VM 980 (snapshot van 12-10, met `--skip-missing-tables`), dan 1.0.0. Zo niet: fix,
  rc3, en rc3 pas uitbrengen na een geslaagde volledige DR-test.
- **rc4 (besluit 2026-10-19):** rc3 is niet uitgebracht. De DR-test met rc3 liep ~2,8 MiB/s
  (~3,5 dag); parallel lezen over SFTP haalde vanaf VM 980 ~7,6 MiB/s. Daarom rc4 = rc3 +
  vooruitlezen over SFTP (4 eigen verbindingen). Volgorde: volledige DR-test op VM 980 volgens de
  gids (SFTP, Storage Box) → rc4 uitbrengen en om tests vragen → zelf een volledige DR van een
  productie-instantie van ~250 GB via S3 en via SMB. Drie volledige DR-restores vóór 1.0.0.
  Problemen of meldingen van gebruikers: rc5.
- **1.0.2** (plan akkoord 2026-11-04): punten 1, 2 en 5 hieronder, de Bin, nieuwe screenshots en
  het polish-punt over de schatting van `target:add`. Besluiten 2026-11-04:
  - `--salvage` haalt ook bij een kapotte database terug wat kan: bestanden zijn per gebruiker
    gescheiden en het waardevolst. Kan de database niet terug (dump onleesbaar, of past niet op
    deze installatie), dan blijft de verse database staan en gaan data en config van de backup
    naar `<datadir>/ngb-salvage-<snapshot>/`; vanaf daar is het handwerk. Exitcode 2.
  - De DR-test met een backup mét tabelstructuur, zonder `--skip-missing-tables` (punt 3), is
    nog niet gedaan en wordt ingepland vóór de release van 1.0.2. Ingepland (2026-11-04): een
    verse snapshot van nc01 (gemaakt met 1.0.1, dus met tabelstructuur) volgens de DR-gids
    terugzetten op VM 980 met de 1.0.2-build, over **SMB** (Storage Box; besluit 2026-11-04:
    SMB in plaats van SFTP, zodat de DR-test de nieuwe SMB-leescode op echte schaal en over de
    echte lijn vanuit Canada test; vorige meting 2,6 MiB/s, verwachting ~1 dag voor 1 TB), zonder
    `--skip-missing-tables`; daarna `--salvage` op een deel van de bestanden (moet hetzelfde
    resultaat geven, exitcode 0). Uitvoeren met Dillard, die VM 980 klaarzet; deze week, vóór
    de release. Screenshots akkoord (2026-11-04).
  **DR-test 1.0.2 over SMB (VM 980, snapshot a86271ed van nc01, 983 GiB, gestart 2026-11-04):**
  index lezen 8 uur (~1 bestand/s; daarna versneld naar 0,66 s/bestand, gemeten vanaf VM 980);
  restore zonder opties (geen `--install-apps`, geen `--skip-missing-tables`) liep ~12 MiB/s
  (SFTP eerder 2,8-7,6; SMB vóór 1.0.2 2,6). Na 392 GiB viel de SMB-verbinding weg en bleef de
  restore op 100% CPU hangen: de smbclient-extensie geeft bij een mislukte read een string met
  lengte -1. Opgelost (controle + nieuwe verbinding), plus hervatten: `--force` laat bestanden met
  dezelfde grootte en mtime staan. Hervat 2026-11-05 07:21 UTC na `maintenance:mode --off`
  volgens de gids; binnen 10 min voorbij de 392 GiB. SMB op sub5 na de test weer uitzetten.
  **Resultaat (klaar 2026-11-06 02:11 UTC, nazorg 02:27):** hervatte run 18 u 50 min, exit 0, 150.755
  bestanden; 7-13 MiB/s (langzamer vanaf ~18 uur Duitse tijd, oorzaak niet vastgesteld). Vergeleken
  met nc01: 150.467 van 150.758 bestanden gelijk in grootte en mtime, 397 op hash zonder verschil;
  gebruikers, agenda's, contacten, shares en Deck gelijk; bestanden, agenda en contacten via WebDAV
  getest als gebruiker. `backup:restore --salvage` op 16.904 bestanden: exit 0, geen verschil. Niet
  vastgesteld: de 50.080 "updated" bij `files:scan`. Zonder `--install-apps` 51 van de 81 apps aan.
  VM's 980-982 en de sim-backups op OVH en sub6 opgeruimd.
  **Naar 1.0.3 (besluit 2026-11-06):** lege mappen komen niet terug (3.982 op nc01, 2.076 daarvan in
  `files`, verklaart vrijwel zeker de 2.370 "removed" bij `files:scan`). De backup legt alleen
  bestanden vast (`walk()`), dus oudere snapshots hebben ze niet. Voor een DR acceptabel, wel
  fixen; issue #27. Daarna kleine volledige simulaties; een DR van 1 TB is hiervoor niet nodig.
  **Salvage vóór de release getest (besluit 2026-11-06):** nieuwe modus `salvage-files` in
  `full-restore-roundtrip.sh`, ook in CI: één pack beschadigd en één weg. Eerst stopt de restore,
  daarna `--salvage --force` volgens de gids. Vond één fout: bij een ontbrekend bestand wees de
  melding niet naar `--salvage` (opgelost).
  Stand 2026-11-04 (`polish`, gepusht): cron-waarschuwing + tick vanaf de pagina +
  voortgang van de db-fase; `--salvage` voor `backup:restore` en `backup:restore:full`; S3
  vooruitlezen (8 ranges tegelijk, met `SaveAs` naar de spool); SMB in leesacties van 8 MiB
  (gemeten met netem, 130 ms RTT: 4,5 → 18 MiB/s per leesactie; een volledige restore over SMB
  met vertraging is nog niet gemeten); Bin-tabblad; schatting `target:add`; nieuwe screenshots
  (1–3 vervangen, 4-bin erbij; in `info.xml` bij de release naar tag v1.0.2 laten wijzen en
  4-bin toevoegen). Getest: unit (208), psalm, integratie NC35 sqlite/pgsql, S3/SFTP/FTP/SMB,
  volledige restore met `--salvage`. **1.0.2 uitgebracht 2026-11-06** (tag `v1.0.2`, PR #28).
- **Naar 1.0.3, uit de reviews van 1.0.2 (achteraf gedraaid, 2026-11-06):**
  1. Lege mappen (#27).
  2. Een volle schijf onder `--salvage` telt als beschadigde backup en de restore gaat door; zonder
     `--salvage` wijst de melding er ten onrechte naar. `fwrite` controleren, schrijffouten stoppen de
     restore (`Repository::restoreEntries`; ook `RestoreService::writeFile` nakijken). Beide reviews.
  3. Hervatten: controle op de doelmap vóór het overslaan, en tijdelijke bestanden ook opruimen in
     een map waar alles al klopt.
  4. Alleen `.ngb-restore-spool-<hex>` opruimen.
  5. Salvage-test: tijdelijke bestanden recursief zoeken; `admin` en `frtest` apart controleren.
  6. Nog nakijken: lease verversen bij overgeslagen bestanden; fout ná de database-commit
     (`restoreOwnAppConfig`) en tabellen die na een rollback blijven staan; backups zonder cron
     via de pagina (eerlijke beurten, stappen die de webtimeout halen); Bin verversen en fouten
     tonen; SMB-uitzondering bij het openen van een pack onder `--salvage`.
  Niet doen: bij hervatten de inhoud vergelijken (grootte en mtime is ook het criterium van de backup).
  **Stand op branch `1.0.3` (2026-11-06):** punten 1-6 gebouwd. Lege mappen staan in het metarecord
  van de snapshot, niet tussen de bestanden: 1.0.2 en ouder lezen zo'n snapshot gewoon en slaan alleen
  de lege mappen over. Geen webtimeout-wijziging zonder cron: alleen in de code nagelopen, niet getest
  (Nextcloud zet de PHP-tijdslimiet ruim, een gestopte stap wordt overgedaan); wel eerlijke beurten.
  Bin leest in delen met teller en balk (besluit 2026-11-06, ook met oog op meerdere backups per
  dag). Getest: unit (volle schijf op echte tmpfs), integratie NC35 sqlite/pgsql/mysql, sftp, salvage,
  salvage-files; Bin in een echte browser met vertraagde verzoeken (1 van 7 t/m 7). Nog: reviews
  vóór de PR, README-regels bij de versiecommit.
  **Simulaties (2026-11-06, NC 34.0.4, 2 GB, lokale SFTP, `~/dev-local/ngb-sim/sim.sh`):** normaal
  (pgsql), stop en hervat (pgsql → MariaDB, restore met kill -9 gestopt), volle schijf met `--salvage`:
  alle drie geslaagd, alle 3.101 gebruikersbestanden en 7 lege mappen gelijk, share, agenda en WebDAV
  werken. Vond één fout, opgelost: na een kill bleven vergrendelingen tot 2 uur staan, waardoor de
  backup van stap 11 werd geweigerd. `files:scan` "Updated" zijn in de gemeten run alleen mappen
  (mtime van mappen wordt niet teruggezet, dus nieuwe mtime en etag; bestanden ongemoeid). "Removed":
  o.a. `cache` van een gebruiker, die de backup uitsluit. Waarschijnlijk verklaart dit ook de 50.080
  "updated" op nc01, niet op nc01 zelf vastgesteld.
  **Naar 1.1.0 of 1.2.0 (besluit 2026-11-06):** alle mappen krijgen bij een restore hun oorspronkelijke
  tijd terug. Hoort zo, vooral bij oudere verzamelingen: de maptijd wordt gebruikt om in te schatten
  wanneer een map is aangemaakt. De backup moet dan de tijd van alle mappen vastleggen en de restore
  die aan het eind terugzetten; werkt pas vanaf de eerste backup met die versie. Op de roadmap onder 1.1.0.
  **1.0.3 uitgebracht (2026-11-06)**, ook op nc01 geïnstalleerd.
- **Branches (besluit 2026-11-06):** werk voor een versie op een branch met die naam (`1.0.3`);
  `polish` alleen voor kleine cosmetische zaken, per geval bekijken of en wanneer die gemerged
  worden. SMB staat uit op sub5 en sub6; sub6 is het testaccount, eerst aanzetten voor een SMB-test.
  Na 1.0.3 gaat het werk naar `1.1.0`. Een spoedfix die niet kan wachten gaat op `1.0.4` vanaf `main`,
  krijgt een eigen merge en release; daarna `main` in `1.1.0` mergen, zodat daar met de fix getest wordt.
- **1.0.1** (uitgebracht 2026-11-01): alleen de kleine punten (besluit 2026-10-30): 4, 6–13. Punten 1, 2 en 5 gaan naar
  1.0.2 (README-roadmap aangepast); punt 3 is een test, ingepland voor de week van 2 november,
  niet aangekondigd en los van de release. Voor 1.0.2 ook: nieuwe screenshots (het labelveld bij
  "Back up now" en het tabblad Docs staan er nog niet op; besluit 2026-11-01), en de prullenbak
  van herstelpunten naar een eigen tabblad "Bin" naast "Backup and restore", "Settings" en "Docs":
  onder de lijst met herstelpunten vervuilt hij het scherm (vooral met wat het bewaarbeleid erin
  zet; besluit 2026-11-01). Nieuwe screenshots daarna, zodat de Bin er ook op staat.
  1. **Naar 1.0.2.** (Naar rc4: herstelsnelheid over SFTP.) S3 leest al 16 tegelijk bij index en tree, maar een
     restore leest de packs nog één voor één: ook vooruitlezen via de S3-client.
  2. **Naar 1.0.2.** Achtergrondjobs zonder systeem-cron (issue #13; besluit 2026-10-19). De PR die dit
     oplost zegt "Fixes #13" (bevestigd: #13 was de cron; besluit 2026-10-21):
     a. **Waarschuwen** in de beheerpagina en `backup:status`: modus uit `core backgroundjobs_mode`
        (`ajax`/`webcron`/`cron`) en de laatste run uit `core lastcron`. Niet op `cron`, of de
        laatste run te lang geleden: melding met de cron-regel erbij ("Backups only move while
        someone has Nextcloud open"), en "waiting for background jobs" als een lopende backup lang
        geen stap zette.
     b. **De pagina laat de backup lopen** zolang ze openstaat: in `ajax`/`webcron` voert de
        statusaanroep die de pagina toch al herhaalt ook een korte, begrensde stap uit (zoals de
        korte stappen die AJAX-cron nu al krijgt). "Back up now" werkt dan ook zonder cron zolang
        het tabblad openstaat; de melding zegt dat geplande backups echte cron nodig hebben.
        De melding zegt (zonder werkende systeem-cron): backups hebben systeem-cron nodig, ook de
        gewone nachtelijke; zo stel je cron in (link naar de Nextcloud-documentatie over
        achtergrondjobs voor de versie van de server, nu
        https://docs.nextcloud.com/server/34/admin_manual/configuration_server/background_jobs_configuration.html,
        versienummer uit de server, niet vast); zolang er geen cron is, loopt een backup die je
        met de knop start alleen door terwijl de NG Backup-pagina openstaat.
     c. **Voortgang in de databasefase** (issue #13): nu staat er alleen "running (db)", wat er
        hetzelfde uitziet als vastzitten. Toon "running (db: 47/183 tables)" zoals de bestandsfase
        een percentage toont, en "waiting for background jobs (last ran 12 min ago)" als een run
        een tijd geen stap zette, ook bij een cron die is blijven staan.
     Niet doen: de cron-modus vanuit de app omzetten (zonder echte cron-regel stopt alles, en
     `cron.php` zet de modus zelf op `cron`), en geen `exec php occ backup:run &` vanuit de knop
     (vaak uitgeschakeld, niet op hosted, buiten Nextcloud om lastig te volgen en te stoppen).
  3. Volledige DR-test met een backup die al de tabelstructuur bevat (gemaakt met rc2 of later),
     zonder `--skip-missing-tables`: dat pad is op 1 TB nog niet getest.
  4. **Label bij "Back up now"** (besluit 2026-10-19): een optioneel tekstveld naast de knop; de
     tekst gaat als label van de snapshot mee (nu kan dat alleen met `occ backup:run -l`; de knop
     stuurt een leeg label, geplande runs krijgen "scheduled"). Raakt alleen de UI en een
     bestaande parameter. Ten hoogste 100 tekens — **klaar** (2026-10-30).
  5. **`--salvage`** voor `backup:restore` en `backup:restore:full` (besluit 2026-10-22): terughalen
     wat kan, een bestand dat niet te lezen of te ontsleutelen is overslaan en aan het eind
     opsommen, in plaats van stoppen. **Naar 1.0.2** (besluit 2026-10-30).
  6. **Tijdelijke bestanden van een afgebroken restore opruimen** (gevonden in de SMB-DR van
     rc6, 2026-10-24): de rc5-poging die stopte liet `VID_0009.mp4.ngb-restore-<id>` staan; de
     geslaagde restore daarna haalde het niet weg, en `files:scan` maakte het zichtbaar in Files.
     Een restore ruimt `*.ngb-restore-*` in de mappen die hij terugzet op (alleen bestanden met
     precies dat achtervoegsel en 6 of 12 hextekens) — **klaar** (2026-10-30).
  7. **Eén bestand terugzetten met `backup:restore`**: een pad naar een bestand zet 0 bestanden
     terug (er komt een `/` achter); nu werkt alleen een map. Gold alleen voor `--to-directory`;
     naar de bestanden van een gebruiker werkte een los bestand al — **klaar** (2026-10-30).
  8. **Uitleg (i) bij de prullenbak van herstelpunten** (besluit 2026-10-25): bij "removed by
     retention policy" een infoknop met wat het betekent: het bewaarbeleid houdt voor oudere dagen
     één herstelpunt per dag (het laatste), weken en maanden; de rest gaat naar de prullenbak en
     wordt pas na de ingestelde wachttijd (`delete_delay_days`, standaard 30) echt verwijderd, en is
     tot die datum terug te zetten. Aanleiding: de beheerder zag "19-10 13:12 – after rc4 upgrade
     removed by retention policy" en dacht dat er iets was weggegooid. `occ backup:trash` zegt
     hetzelfde onder de lijst — **klaar** (2026-10-30).
  9. **Tijdzone in `occ backup:status`**: de tabel toont de servertijd (UTC), de webinterface de
     tijd van de beheerder; dat leest als een verkeerde starttijd. Zet de zone in de kolomkop
     ("started (UTC)") of toon de tijden in de zone van het schema. Gedaan: beide, en ook in
     `backup:list`, `backup:trash` en `backup:browse` — **klaar** (2026-10-30).
  10. **User-restore op gebruikersnaam** (issue #22, 2026-10-27): `backup:user:restore <locatie>
      New_User` gaf alleen "is not a recorded user export"; het argument moet het manifestpad
      zijn, dat alleen `backup:user:backup` eenmalig toonde. Nu: `backup:user:list` toont de
      exports, een kale uid werkt bij precies één export, anders een lijst om uit te kiezen —
      **klaar** (2026-10-27).
  11. **Tabblad "Docs" in de beheerpagina** (besluit 2026-10-27): een derde knop naast "Backup and
      restore" en "Settings", met links naar de HOWTO (`docs/HOWTO.md`), de DR-gids
      (`docs/DISASTER-RECOVERY.md`) en de roadmap (README, `#roadmap`) op GitHub, elk met een
      regel wat erin staat. Nu zijn ze alleen via de README te vinden. Zichtbaar ook zonder
      sleutel, zodat de gids vindbaar is vóór de eerste installatie-stap. "NG Backup is in beta"
      gaat uit de feedbackregel — **klaar** (2026-10-27).
  12. **SFTP-sleutel zonder regeleinden** (issue #24, 2026-10-28): het veld "Private key" op de
      beheerpagina is één regel, dus een geplakte sleutel verliest zijn regeleinden. NC34
      (phpseclib 2) las dat nog, NC35 (phpseclib 3) weigert een OpenSSH-sleutel dan met "Unable
      to read key". De regeleinden worden nu teruggezet vlak voor gebruik — **klaar** (2026-10-28).
  13. **"database is locked" bij het begin van `backup:restore:full` op SQLite** (CI, 2026-10-26
      bij #22 en 2026-10-29 op `main` na de merge van 1.0.0): de restore stopt meteen na het
      aanzetten van de onderhoudsmodus. Niet altijd, dus een tweede proces dat op hetzelfde moment
      de database gebruikt (cron, een webverzoek of de opstart van de container). Kan ook bij een
      echte restore naar SQLite gebeuren. Oorzaak (2026-10-29): SQLite (WAL) begint een transactie
      als lezer; schrijft een ander proces tussen ons eerste lezen en ons eerste schrijven, dan
      faalt dat schrijven direct (geen wachttijd helpt). In CI was dat de installer, die
      "installed" zet en daarna nog seconden doorschrijft. Nu neemt de restore eerst het
      schrijfslot en wacht hij op de ander; de SQLite-test draait met een tweede schrijver
      ernaast — **klaar** (2026-10-29).
- **DR-tests over databasegrenzen** (besluit 2026-10-20; productie nc01 draait PostgreSQL): na
  de MariaDB→PostgreSQL-fout (tellers, rc5) elke overstap in de integratietest (`to-pgsql`,
  `to-mysql`, `to-sqlite`, ook in CI). Volle DR-tests met echte data: vóór 1.0.0 de S3-simulatie
  (MariaDB-bron, 138 GB) nogmaals naar een MariaDB-doel en de SMB-simulatie naar een SQLite-doel;
  **na 1.0.0** de 1 TB van nc01 (PostgreSQL) naar een MariaDB-doel.
- **Polish:** `target:add` toonde bij het eerste indexbestand al "about 642 min left" (S3,
  4.568 bestanden, daarna binnen een minuut klaar): een schatting pas na ~5% of na meer dan
  een paar bestanden.
- **Overzicht en volgorde per versie (besluit 2026-12-01).** De details staan bij de genummerde punten
  hieronder (lijst 1.1.0/1.2.0); dit is de volgorde waarin we ze oppakken.
  **1.2.0**
  1. Feedbackvraag weghalen (punt 9) — klaar 2026-12-01.
  2. Volledige restore zonder andere schrijvers tijdens de database-restore (punt 13) — klaar 2026-12-01.
  3. Restore in de webinterface: sneller bladeren, rustigere tabel, terugzetten per gebruiker
     repareren (ook verwijderde bestanden en versies), Team-mappen (#32) (punt 11) — klaar 2026-12-02.
  4. Meerdere uploads tegelijk, met een instelling, standaard 2 (punt 3) — S3 klaar 2026-12-03; SFTP
     niet (besluit 2026-12-03, gemeten: geen winst bij een gewone lijn).
  5. Alleen de database terughalen, CLI-only (punt 10) — gebouwd 2026-12-03.
  Klaar: host keys in de webinterface duidelijker (punt 14, 2026-12-01).
  **1.2.1** (#38, besluit 2026-12-07): geheugen. De laatste stap van een backup laadde de blob-index een
  tweede keer en liep bij een grote locatie tegen de 512 MB aan; de run bleef op "waiting" staan. Nu:
  alleen de catalogus opnieuw lezen, de index compact (32 bytes per blob) en in porties uit de cache,
  ook bij controle en opruiming, en na drie keer geheugentekort op rij faalt de run met een melding.
  Gebouwd 2026-12-07.
  **1.3.0**
  6. SMB sneller (punt 7; doorgeschoven van 1.2.0, besluit 2026-12-01).
     **Gebouwd 2026-12-11 (schrijven):** schrijven in blokken van 8 MiB rechtstreeks via de native
     extensie, zonder grootte-stat achteraf (de server bevestigt elke byte) en met een native rename:
     een klein bestand 12 → 6 round trips. Gemeten (Samba-container, netem 130 ms): ruwe schrijfsnelheid
     4,0 MiB/s in 1 MiB-blokken, 15,2 in 8 MiB (groter helpt niet); back-up van 256 MiB 120 s → 66 s,
     zonder vertraging 9 s. Restore en deep verify identiek. Meerdere uploads tegelijk kan niet: PHP
     wacht op één libsmbclient-aanroep tegelijk (ook lezen was al 8 MiB en vooruitlezen in één verbinding).
  7. Support-knop in de app (punt 12).
  8. Volledige restore op de draaiende installatie, in een eigen restore-modus (zie onder "Doorgeschoven
     naar v1.3.0").
     **Besluit 2026-12-11:** in 1.3.0 alleen via occ (`backup:restore:full --in-place`), de webinterface
     later (restore-modus); vangnet-back-up standaard aan (`--no-safety-backup`).
     **Gebouwd 2026-12-11:** eerst een back-up van de huidige toestand, vastgepind, met het commando om
     terug te gaan; dan in onderhoudsmodus: nieuwe bestanden/mappen bepalen (StrayFiles: de gegevensmap
     naast het herstelpunt aflopen in de volgorde van TreeWalker, zonder lijst in het geheugen) en
     controleren dat ze op hetzelfde bestandssysteem staan, database terug, nieuwe bestanden naar
     `ngb-moved-<datum>-<tijd>-<snapshot>`, bestanden terug (gelijk op grootte en tijd blijft staan),
     config terug. `--compare-content`: ook de inhoud vergelijken (blokken van 4 MiB met de sleutel
     gehasht, zoals een back-up), tegen ransomware die grootte en tijd laat staan. Weigering vóór een
     wijziging (NothingChangedException) zet onderhoudsmodus weer uit; geen salvage-map in place.
     Getest: unit (InPlaceRestoreTest) en `tests/integration/inplace-restore.sh` op SQLite, PostgreSQL en
     MariaDB (wijzigen, terugzetten, `--compare-content`, ongedaan maken met het vangnet), ook in CI.
     **Tests 2026-12-12 (1.3.0):**
     - Keten: back-up, DR op een verse installatie (PostgreSQL), daarna op de herstelde server
       `--in-place --compare-content` en ongedaan maken; alle vijf herstelpunten deep verify OK.
     - Echte Storage Box vanaf de laptop, 2,4 GB in 3.006 bestanden: SMB (sub6) eerste back-up
       240 s, tweede 13 s, deep verify 438 s, restore 236 s; SFTP (sub1) 288 s / 12 s / 926 s / 815 s.
       Alles identiek; in place over SMB goed. SFTP leest hier ruim drie keer zo traag terug als SMB
       (SFTP niet veranderd in 1.3.0): later uitzoeken.
     - Veel bestanden (lokaal, 100.000 bestanden bij 4 gebruikers, daarna 7.000 nieuw, 1.000
       gewijzigd, 1.000 gewist): in place met vangnet 25 s (piek 238 MiB), nogmaals zonder werk 9 s
       (206 MiB), met `--compare-content` 37 s (211 MiB). Eerste back-up 68 s (182 MiB).
     **Review vóór de release (2026-12-12), opgelost:** een weigering vóór de restore (verkeerde
     versie, vangnet kon niet starten) adviseerde opnieuw te draaien met `--no-safety-backup`; nu
     "Nothing was restored". Vooraf geweigerd (niets veranderd): een symbolische link of een map op
     de plek van een bestand uit het herstelpunt, een koppelpunt (ook een bind mount met hetzelfde
     apparaatnummer, via /proc/self/mountinfo), een herstelpunt van een andere installatie
     (instanceid). Een leesfout gold in `readFull` als einde van het bestand. Wekelijkse controle:
     een gestopte controle telt niet voor de week, opnieuw een dag na het einde. Kleine UI-punten.
     **PR-review 1.3.0 (2026-12-13), opgelost:** in place een locatie die bezet is (opruiming) of
     een weigering terwijl een eerdere restore halverwege stopte: geen verkeerd advies meer, de reden
     blijft zichtbaar; de prefix-mismatch wordt genoemd; `--install-apps` mag ontbrekende tabellen
     van een nog te installeren app oplossen; een map die niet te lezen is, een bestand waar het
     herstelpunt een map heeft, en een uitsluiting zonder `*` (letterlijk) worden vooraf afgevangen;
     `backup:status` toont aantallen van een controle; de wekelijkse controle telt ook een controle
     die pas net eindigde; de wekelijkse opruiming van een locatie die bezet is door een controle
     wacht in plaats van een week over te slaan; botsende versienamen in een Team-map krijgen een
     nummer; de keuze "wekelijkse controle" wordt altijd opgeslagen; een nieuwe monitoringsleutel
     gaat niet verloren bij wisselen van tabblad.
     **Bewust niet in 1.3.0 (later bekijken, voor 1.4.0):** de veiligheidsback-up hergebruikt een
     bestand met dezelfde grootte en tijd (gedocumenteerd in HOWTO 9), en kan een geplande back-up
     overnemen die net startte; één installatiebrede lock voor `restore:full` en `restore:db --tables`
     tegelijk (ook: lease-verversing die met een teruggedraaide transactie verloren gaat); een
     controle die na stoppen nog leest terwijl een opruiming omvormt; een controle die lang leest
     zonder de lease (900 s) te verversen; een diepe controle die een index die tijdens de controle
     verdwijnt niet opmerkt, en per 64 packs de hele index doorloopt (snelheid, past bij 1.4.0); de
     wekelijkse controle die een handmatige controle van een ouder herstelpunt meetelt; een controle
     die tijdens de scan van een groot herstelpunt niet wijkt voor een back-up; een melding over
     onleesbare bestanden die wegvalt als PHP precies na "klaar" geen geheugen meer heeft; een latere
     back-up die een `ngb-moved-*`-map bevat kan bij in place een daarna bewerkt bestand daarin
     overschrijven; een diepe controle leest per stap het hele herstelpunt opnieuw in (snelheid,
     1.4.0); een bladerlijst van een groot herstelpunt die nog niet in de cache staat wordt zonder
     tijdslimiet opgebouwd, en meerdere klikken bouwen hem tegelijk (één opbouw per herstelpunt,
     1.4.0); twee kopieën van `readFull` (Repository en BackupRun) samenvoegen.
     **Extra review 1.3.0 (2026-12-13), opgelost:** een controle van een verwijderde locatie wordt
     meteen gestopt in plaats van een uur als "onbereikbaar" de wachtrij en opruiming op te houden;
     een controle houdt alleen de opruiming van haar eigen locatie op, niet die van alle locaties;
     `occ backup:restore` van Team-map-versies print geen reeks "0/N"-regels meer.
     Niet overgenomen: bestanden met een ongeldige naam in een nieuwe map gaan mee
     met die map (zo bedoeld en gedocumenteerd in HOWTO 9).
  8a. Prullenbak en versies van een Team-map zelf terugzetten (`__groupfolders/<id>/trash|versions`,
     vervolg op punt 11d; besluit 2026-12-04: naar 1.3.0).
     **Gebouwd 2026-12-09:** zoals bij een gebruiker, naar een nieuwe map in de Team-map, alleen met
     new-folder. Op schijf: met aparte opslag (standaard sinds groupfolders 20.1) `__groupfolders/<id>/trash`
     en `/versions`, anders `__groupfolders/trash/<id>` en `versions/<id>`. Versies staan per bestands-id
     (`<id>/<tijd>`); het pad komt uit de filecache in de databasedump van het herstelpunt, en anders
     blijft "file <id>". Bij het bladeren (pagina en `occ backup:browse`) staat het pad naast het nummer
     en op de pagina elke versie met zijn datum (2026-12-10): de namen worden de eerste keer uit de dump gelezen en
     daarna bij de bladerlijsten bewaard (`BrowseCache::names()`). Lukt het lezen niet, dan zie je de
     nummers met een melding.
  8b. Eén `backup:restore:db --tables` tegelijk: een exclusieve lock voor de hele installatie, genomen
     vóór het lezen en aanzetten van de onderhoudsmodus en vrijgegeven na het uitzetten
     (reviewbevinding PR #37; besluit 2026-12-07: naar 1.3.0). Nu kunnen twee restores die vrijwel
     tegelijk starten de onderhoudsmodus voor elkaar uitzetten: de lock per locatie is gedeeld en houdt
     ze niet tegen. De kans is klein, want in onderhoudsmodus biedt `occ` de app-commando's niet aan,
     en elke restore is één transactie. Tabellen tonen en exporteren hoeven de lock niet.
     **Gebouwd 2026-12-08** (lease van 15 minuten, ververst tijdens het werk).
     Blijft over (reviewbevinding 2026-12-08, zeldzaam): het verversen gebeurt binnen de transactie. Duurt
     die langer dan 15 minuten en wordt hij teruggedraaid, dan kan een tweede restore die al wacht de lock
     krijgen vlak voordat de eerste de onderhoudsmodus uitzet. Een oplossing vraagt een lock buiten de
     databaseverbinding van de restore.
  8c. Meerdere bestanden en mappen tegelijk terugzetten (besluit 2026-12-07): op de Restore-pagina
     selectievakjes in de geopende map, met "alles selecteren"; één modus en één run voor de hele
     selectie. Nu kan het per keer één bestand of één hele map. De selectie geldt binnen één map en
     vervalt bij het openen van een andere map. Bij het bouwen: bij "nieuwe map" alles in dezelfde nieuwe
     map; de run meldt per onderdeel wat niet lukte; alleen onderdelen van dezelfde soort samen
     (bestanden, prullenbak, versies, Team-map). Voorstel: ook `occ backup:restore` met meer paden.
     **Gebouwd 2026-12-09** (`RestoreService::restorePaths()`, `selectionKind()`): de selectie wordt
     teruggezet als de map waarin ze staat, met alleen de gekozen onderdelen, dus het herstelpunt wordt
     één keer gelezen. Meerdere alleen in een map die zelf terug te zetten is (binnen de bestanden van één
     gebruiker of Team-map, één prullenbak of één versiegeschiedenis), en hooguit 1000 per keer. Bij
     replace gaat alleen wat ín de gekozen mappen extra is naar de prullenbak. `occ backup:restore` neemt
     meer paden. Zoals bij één onderdeel stopt de run bij een beschadigd bestand; met `--salvage` (occ)
     gaat hij door en meldt hij per bestand wat niet lukte.
  8d. Controle van een herstelpunt via de beheerpagina (verzoek van een gebruiker zonder `occ`; besluit
     2026-12-08): nu kan het alleen met `occ backup:verify`. Twee knoppen achter elke geslaagde backup:
     "Verify" (snel: index opnieuw gelezen, alle blokken en packs aanwezig) en "Verify deep" (downloadt
     en ontsleutelt alles; alleen op verzoek, vanwege de belasting, met vooraf de hoeveelheid data in
     beeld). De periodieke controle is altijd de snelle en staat in de instellingen van de locatie.
     Bij het bouwen: als achtergrondjob in stappen die na een onderbreking verdergaan (nu loopt een
     controle in één keer door), niet tegelijk met een backup; voortgang en uitslag op de pagina, een
     melding aan de beheerders bij problemen. Voorstel: periodiek = wekelijks, het nieuwste herstelpunt.
     **Gebouwd 2026-12-08** (`VerifyRunService`, `VerifyJob`, `Repository::verifyStep()`): per pack op
     naam, zodat één naam onthoudt waar de controle is; een eigen job, zodat een afgebroken controle geen
     backup ophoudt; wijkt binnen seconden voor een backup; de wekelijkse opruiming wacht op een controle.
     Wekelijkse controle standaard uit (besluit gebruiker 2026-12-08): aan te zetten bij het aanmaken van
     een locatie; voor bestaande locaties via Edit, vermeld in de release notes en de HOWTO.
     `occ backup:verify` blijft in één keer.
  8e. Status voor monitoring (besluit 2026-12-08): een gedocumenteerd adres, alleen lezen, met een eigen
     sleutel. Aanzetten, sleutel maken en intrekken op de Settings-pagina (dus ook zonder `occ`);
     standaard uit. Bewust weinig gegevens, zodat het adres niet te veel lekt: per locatie de naam, de
     laatste backup (tijd), de grootte en of die geslaagd is; plus één algemene status, ok of nok. Geen
     foutmeldingen, bestandsnamen, servernamen of inloggegevens: de details staan op de beheerpagina.
     Voorstel: nok als de laatste backup van een locatie mislukte of de laatste geslaagde te oud is
     (dezelfde grens als de bestaande waarschuwing).
     Niet via de app serverinfo: die heeft (7.0.0, Nextcloud 35, bekeken 2026-12-08) geen mogelijkheid
     voor andere apps om gegevens toe te voegen. Wel dezelfde werkwijze: een OCS-adres met een sleutel in
     een header (niet in de URL, want die komt in logbestanden) en bescherming tegen raden.
     **Gebouwd 2026-12-08** (`MonitoringService`, `MonitoringController`): alleen de hash van de sleutel
     wordt bewaard. De grens voor "te oud" volgt het schema van de locatie in plaats van de vaste 2 dagen:
     nok als er geen geslaagde backup is sinds het op één na laatste geplande moment (dagelijks: na
     ongeveer 2 dagen). Een locatie zonder schema is alleen nok na een mislukte backup.
  8f. Twee randgevallen bij geheugentekort (reviewbevindingen PR #39; besluit 2026-12-08: naar 1.3.0):
     (a) raakt het geheugen op bij het melden, nadat het herstelpunt al is vastgelegd, en is dat de derde
     keer op rij, dan krijgt een gelukte backup de status mislukt: de afhandeling moet de run dan als
     klaar opslaan (niet alleen het tellen overslaan, anders kan hij blijven wachten); (b) raakt het
     geheugen op terwijl de catalogus-lock wordt genomen, dan is het id nog niet bekend bij de
     afhandeling en blijft de lock staan tot hij verloopt (300 s).
     **Gebouwd 2026-12-08:** (a) eerst opslaan, dan melden; (b) het id staat vast vóór de lock bestaat.
     Beide getest met een geforceerd geheugentekort.
  **Later (uit te werken, geen versie)**
  9. **Zelfbediening voor gebruikers** (eigen bestanden terugzetten vanuit de Files-app). Eisen (besluit
     2026-12-01): een instelling op de beheerpagina, standaard **uit**; een gebruiker kan alleen
     **lezen** (bladeren en terugzetten naar zijn eigen bestanden), nooit backups wijzigen, verwijderen,
     pinnen of de opruiming beïnvloeden. Uiterst voorzichtig: ook een bug of ransomware die namens de
     gebruiker handelt mag geen backup kunnen muteren; een aparte beveiligingsreview vóór het bouwen.
     Pas na de volledige restore op de draaiende installatie: eerst de restorekant goed afgeschermd.
  10. **Externe opslag meenemen** (§3.4): koppelingen van External storage (SFTP, SMB, WebDAV, S3,
     lokaal/NFS) en primaire object storage, via de opslaglaag van Nextcloud. Externe koppelingen
     standaard niet, per koppeling aan te zetten. Nu: niet ondersteund en zonder waarschuwing
     overgeslagen (README "Known limitations").
  11. De sleutel niet op de locatie opslaan (kit als enige kopie, met waarschuwing).
  12. Automatische export per gebruiker in het gewone schema.
  13. Backlog uit de pre-beta review (geheugen bij zeer grote installaties, twee servers op één
     locatie, echte sleutelrotatie, wachtwoorden niet op de opdrachtregel, packs zonder index).
  14. Bevestigingscode van de kit blijft (besluit 2026-12-13): de vastgelegde bevestiging laat zien
     dat de beheerder het kit heeft gezien; de sleutel-slots op de locatie zijn de reserve.
  **Doorlopend:** de README (status, roadmap, Known limitations) bijwerken bij elke release en elke
  wijziging in deze volgorde, op `main` én op de werkbranch.
- **1.1.0** (geen harde datum: een week was een voorzet, langer mag; de releasefrequentie mag omlaag,
  besluit 2026-11-06):
  **Betere melding voor namen die een snapshot niet kan bevatten** (backslash, stuurteken, geen UTF-8):
  een eigen melding in plaats van "unreadable" met het advies over rechten. Zegt dat deze bestanden of
  mappen in de backup ontbreken, geeft voorbeelden van de paden en vraagt ze te hernoemen; de volgende
  backup neemt ze mee. Alleen als Nextcloud-melding: de app mailt niet zelf, of meldingen gemaild worden
  is de keuze van de beheerder (besluit 2026-11-06).
  **Stand op branch `1.1.0` (2026-11-07):** klaar: betere melding, punten 2, 4, 5, 6 en 8, en de maptijden
  (`files:scan` na een volledige restore: 0 "Updated" in de simulatie; opslag gepakt in het metarecord).
  Punt 2 reserveert de jobs in `oc_jobs` met één tijdstempel, alleen wat Nextcloud op dat moment zou kunnen
  starten; 6 uur aan, dan 1 uur vrij; bij een crash geeft Nextcloud de reservering na 12 uur zelf vrij;
  de logregels staan op niveau info, dus standaard niet zichtbaar. Pin en notitie staan
  in de catalogus, met een kopie in de database voor de lijsten. Een moment van vóór het instellen van
  een schema start niets. Geen schema: geen melding "geen recente backup", wel een melding aan alle
  beheerders bij het uitzetten en een herinnering, wekelijks zolang een andere locatie een schema heeft,
  anders dagelijks (besluit 2026-11-07). Nog niet getest: de update vanaf 1.0.3, de pagina in een browser.
  1. `backup:key:import` zonder kit: de sleutel-slots van de locatie (`config`) lezen, met de kit
     als reserve als `config` ontbreekt of niet opent. Vergt een andere volgorde van
     `target:add` en sleutelimport (het gevoeligste pad), daarom niet in rc1. Daarna de
     DR-test op PVE02 herhalen zonder kit.
     **Gebouwd (2026-11-07):** `backup:target:add` op een server zonder sleutel kijkt eerst of de
     locatie een repository heeft, vraagt dan een wachtwoordzin (of `--passphrase-file`), opent de
     slots uit `config`, controleert de sleutel tegen de `check` en slaat hem pas dan op; geen
     kitbevestiging, dus backups wachten op een nieuwe kit. Nieuw bestand `settings` op de locatie,
     versleuteld met de hoofdsleutel en eenmalig geschreven (bij `target:add` en bij het begin van
     een backup): de verwijdertermijn, anders de standaard 7 dagen. Getest: unit-tests en
     `full-restore-roundtrip.sh 35-apache pgsql no-kit`. Nog open: de DR-test op PVE02 zonder kit.
  2. Instelling "zware achtergrondjobs pauzeren tijdens een backup" (standaard aan, uit te zetten):
     Memories, files_antivirus BackgroundScanner, Recognize, Preview Generator, fulltextsearch.
     Via de reservering/last_run van die jobs (geen apps uitzetten), crashbestendig, maximaal
     ~6 uur achter elkaar, zichtbaar in UI en log. Op nc01 met de hand getest tijdens SMB-run 10.
  3. Snelheid: lezen en uploaden laten overlappen, meerdere bestanden tegelijk lezen, eventueel
     een eigen worker (`occ background-job:worker`). Gemeten op nc01: 55% wachten op de schijf,
     33% op de SMB-upload, ~7% CPU. Vergt extra PHP-processen; botst mogelijk met uitgangspunt 1.
     **Gemeten 2026-11-07 op nc01 (alleen lezen):** de schijf (sdb, 2 TB, ROTA=1) haalt met `dd`
     21 MiB/s met 1 stroom, 37 met 4, 55 met 8. PHP las 8 KiB per verzoek: 5,2 MiB/s. Met
     `stream_set_read_buffer(0)` en blokken van 4 MiB: 26,8 MiB/s. Hulpprocessen die vooruitlezen
     gaven daarbovenop niets (20 MiB/s, ze concurreren). Gebouwd: grote leesverzoeken (commit
     "Read files ... 4 MiB"). Niet gebouwd: meerdere uploads tegelijk; SMB bundelt al per 1 MB
     (icewind/smb), dus winst over een lange lijn vraagt meerdere packs tegelijk.
     **Besluit 2026-11-08: meerdere uploads tegelijk in 1.2.0**, met een instelling (standaard 2)
     zodat de beheerder het afstemt op zijn server en de omvang van zijn backup.
     **Gebouwd 2026-12-03 voor S3** (besluit 2026-12-02: eerst S3, dan SFTP; SMB in 1.3.0;
     WebDAV en FTP niet, te weinig gebruikers): async PutObject via de S3-client van
     files_external, tot N packs onderweg (instelling per locatie, 1–4, standaard 2, kolom
     `uploads`, `occ backup:target:uploads`). Een pack telt pas als opgeslagen (index geschreven)
     na zijn upload; elke stap wacht aan het eind op alles. Gemeten (s3mock, nagebootste lijn,
     176 MiB): 21 s met 1, 15 s met 2, 14 s met 4. Lezen en uploaden overlappen nog niet: de
     uploads lopen terwijl de backup wacht.
     **SFTP: niet gebouwd** (besluit 2026-12-03). Gemeten met phpseclib uit NC35 naar een lokale
     OpenSSH-server met nagebootste vertraging, 128 MB: RTT 30 ms 2,3 s met 1 verbinding, 1,7 s met
     2; RTT 122 ms 6,5 s tegen 4,0 s; maar met een upload van 100 Mbit/s bij RTT 122 ms 13,3 tegen
     12,8 s. Eén verbinding stuurt een pack al in 1024 delen tegelijk (SFTPWriteStream/put()),
     dus pas boven ~150 Mbit/s upload naar een verre locatie is er winst; op een Storage Box
     kunnen parallelle schrijvers de schijven laten zoeken, zoals bij lezen.
  4. **Schema per locatie** (besluit 2026-10-19): in de instellingen van een locatie "uit",
     "dagelijks om HH:MM" of "elke N uur (vanaf HH:MM)". Nu is er één `schedule_time` voor alle
     locaties, één keer per dag. Bij de update wordt de huidige tijd het schema van elke
     bestaande locatie (voor bestaande gebruikers verandert er niets).
  5. **Locaties na elkaar laten starten** in plaats van tegelijk: twee runs die dezelfde schijven
     lezen zijn samen niet sneller (gezien op nc01); wachtende runs zichtbaar als "queued".
  7. **SMB sneller** — **naar 1.3.0** (besluit 2026-12-01) (gemeten 2026-10-21): lokaal netwerk zonder vertraging (Samba-container op de
     laptop, 1,8 GB) back-up 24,9 MB/s, restore 27,6 MiB/s; vanaf Canada naar de Storage Box (130 ms)
     2,6 MiB/s, omdat SMB per blok op het antwoord wacht. Grotere schrijfblokken, en vooruitlezen
     bij een restore zoals SFTP (IReadsAhead) of meerdere packs tegelijk. Een NAS met 1 Gbit haalt
     ~110 MB/s: daar is winst.
     Ook de index: `target:add` over SMB vanaf Canada haalt ~1 indexbestand per seconde (4.927
     bestanden ~85 min), want SMB krijgt geen `getMany()` met verzoeken tegelijk zoals S3 en SFTP.
  6. **Notitie achteraf bij een restorepunt** — **klaar in 1.1.0** (`occ backup:note`, restorepagina), te wijzigen in de lijst. Het label in de snapshot
     is versleuteld en ligt vast; de notitie apart op de locatie bewaren (bijv. in de catalogus),
     zodat een nieuwe server na een DR hem ook ziet.
  8. **Herstelpunt vastpinnen** — **klaar in 1.1.0** (`occ backup:pin`, restorepagina) (besluit 2026-10-25): een herstelpunt dat het bewaarbeleid
     nooit opruimt (bijv. "vóór de upgrade naar NC 35"), in de lijst en met
     `occ backup:pin <snapshot>` / `--unpin`. Op de locatie bewaren (catalogus), zodat de
     opschoning het ziet, ook na een DR; vastgepinde punten tellen niet mee in last/daily/weekly.
  9. **Feedbackvraag weghalen in 1.2.0** — **klaar** (2026-12-01) (besluit 2026-11-07, niet in 1.1.0): de regel "We would like
     to hear how NG Backup works for you ... Share your experience" in de beheerpagina blijft tot
     dan staan. Er komt weinig feedback bij zo'n 150 downloads per versie; geen bericht is goed
     bericht. Het formulier (`experience.yml`) in de issues blijft.
  10. **Alleen de database terughalen, CLI-only** (besluit 2026-11-10). Aanleiding: op nc01 liep
     de automatische AIO-update 34 → 35 vast op een migratie van de (uitgeschakelde) app
     files_archive; AIO had alle apps uitgezet en hun status alleen in het geheugen bewaard, dus
     wat aan stond (en voor welke groepen) was weg. Uit de database in het restorepunt van 02:45
     is `oc_appconfig` (rijen `enabled`) met een eenmalig script gelezen. Te bouwen:
     `occ backup:restore:db <locatie> <snapshot>` met `--tables=` (één of meer tabellen) en
     `--to-directory=DIR` (per tabel een leesbaar bestand, zonder iets aan de database te doen),
     of zonder `--to-directory` de gekozen tabellen terugzetten in de draaiende instantie, in
     onderhoudsmodus, met dezelfde controles als `restore:full` (schema, eigen ngb-rijen blijven).
     Eventueel `--where` voor alleen sommige rijen (zoals `configkey = 'enabled'`). Geen web-UI:
     daar kan een beheerder weinig mee.
     **Gebouwd 2026-12-03:** `occ backup:restore:db <locatie> <snapshot>` toont de tabellen;
     `-t/--tables` (met of zonder prefix), `-w/--where kolom=waarde` (herhaalbaar, alles moet
     kloppen), `-d/--to-directory` (CSV per tabel, NULL leeg, binair base64). Terugzetten: één
     transactie, onderhoudsmodus, wachten op andere sessies (zoals restore:full), vragen of
     `--force`. Tabel moet hier bestaan en de kolommen van de backup hebben; geen gelijke
     hoofdversie vereist (zodat een restorepunt van vóór een mislukte update bruikbaar is).
     Eigen `ngb_`-tabellen geweigerd, eigen rijen in appconfig blijven, tellers (PostgreSQL) gaan
     nooit terug.
  11. **Restore in de webinterface** (besluit 2026-11-25), voor 1.2.0:
     a. Caching, zodat bladeren door een restorepunt sneller gaat.
     b. Een tabel zonder lijnen voor een rustiger weergave.
     c. Bestanden van één gebruiker terugzetten repareren, ook verwijderde bestanden en versies.
     d. Bestanden van Team-mappen terugzetten repareren (issue #32).
     Gebouwd 2026-12-02: (a) mappenlijsten per herstelpunt in de app data (laatste 5, niet in de
     backup); (b) tabel met grootte, aantal bestanden en datum; (c) prullenbak en versies van een
     gebruiker naar een nieuwe map "Restored <datum> (deleted files|versions)", tijd in de naam;
     (d) Team-mappen in alle drie de standen, geschreven via een lid met schrijfrecht (besluit
     2026-12-02: alleen beheerders, leden komen mee met de zelfbediening). Nog niet: prullenbak en
     versies van een Team-map zelf (`__groupfolders/<id>/trash|versions`), naar 1.3.0 (besluit
     2026-12-04).
  12. **Support-knop in de app** (besluit 2026-11-25), voor **1.3.0**: een knop op de pagina in
     Nextcloud met uitleg dat de code open source en vrij te gebruiken blijft, dat support optioneel
     is en te koop via Nextcloud (enterprise support) of rechtstreeks bij Ensembia, en een link naar
     de NG Backup-supportpagina op de website. Overwegen (2026-12-01): daarbij ook een link naar de
     repository en de vraag om een ster in de app store.
     **Gebouwd 2026-12-10:** tab **Support** op de beheerpagina (`Support.vue`): uitleg, knop naar
     `https://www.ensembia.com/<nl|en>/ng-backup/` (Nederlands bij een Nederlandstalige Nextcloud),
     de issues op GitHub, een ster op GitHub en een beoordeling in de App Store. De pagina op
     ensembia.com (NL/EN, prijzen uit "Enterprise support for NG Backup - v2") staat klaar in de
     websitebron; **vóór de release van 1.3.0 online zetten**, anders wijst de knop naar een lege pagina.
     Stand 2026-12-13: de pagina staat online (de link vanuit de app werkt); de menulink via
     "Applicaties" (met NG Backup en CC Operator) volgt in de week van 2026-12-14.
  13. **Volledige restore: geen andere schrijvers tijdens de database-restore** (besluit 2026-11-28).
     Aanleiding: in CI (`full-restore-roundtrip.sh 35-apache sqlite to-pgsql`) faalde de restore
     af en toe met `duplicate key ... oc_activity_pkey`: een ander proces schreef een activiteit
     tussen het legen van de tabel en het terugzetten van de rijen. De restore faalt dan veilig
     (alles teruggedraaid, onderhoudsmodus blijft aan, opnieuw met `--force`), maar beter is het
     te voorkomen.
     Oorzaak (uitgezocht 2026-12-01): de installatie van de verse Nextcloud-container
     (`occ maintenance:install` in de entrypoint) was nog bezig de voorbeeldbestanden van de admin
     te kopiëren en hun rijen te schrijven, terwijl `occ status` al "installed: true" zei. Geen
     achtergrondtaak, dus wachten op `oc_jobs` had niet geholpen; een `LOCK TABLE` op PostgreSQL ook
     niet (dan schrijft de installatie haar rijen ná de restore in de teruggezette database, erger
     dan de veilige rollback). Gebouwd (besluit 2026-12-01):
     a. Vóór het vervangen van de database (na onderhoudsmodus aan en `--install-apps`) wacht de
        restore tot geen andere sessie op de database bezig is (PostgreSQL `pg_stat_activity`,
        MySQL/MariaDB `PROCESSLIST`; bezig = een opdracht, een open transactie of minder dan 5 s
        stil). Na 2 minuten nog bezig: stoppen zonder iets te veranderen, de sessies noemen,
        onderhoudsmodus weer uit. SQLite wachtte al op de schrijfvergrendeling.
     b. De test wacht tot de entrypoint klaar is (Apache draait), niet alleen op "installed: true",
        en test het wachten en het stoppen met een sessie die bezig blijft.
     Grens: de database laat alleen sessies van Nextclouds eigen databasegebruiker zien (MySQL
     zonder PROCESS-recht); een open transactie van een stille sessie ziet MySQL niet.
  14. **Host keys in de webinterface duidelijker** (besluit 2026-11-30, na de upgrade van nc01 naar 1.1.1):
     a. Knop **Test** bij een locatie: een draaiend wieltje (en de knop uitgeschakeld) zolang de test
        loopt. Een SFTP-test met het ophalen van de host keys duurt 5 s of langer; zonder teken dat er
        iets gebeurt klikken mensen nog een keer.
     b. **Bewerken** van een SFTP-locatie: een regel over de host keys, zodat niemand zoekt naar velden
        die er bewust niet zijn. Bijv. "Host keys: 3 pinned" / "Host keys: not pinned", met de uitleg dat
        je ze niet met de hand invoert maar via Test bekijkt en vastzet (of
        `occ backup:target:host-key --set`). Of de vastgezette keys nog bij de server passen, laat de
        regel zien als dat bekend is (bijv. na Test); anders verwijst hij naar Test.
- **1.1.1** (besluit 2026-11-25), vóór 1.2.0, vanaf `main`:
  1. **#33** restore met server-side encryptie: bestanden blijven versleuteld. Eerst de omweg, dan
     echte ontsleuteling.
  2. **#34** SFTP: host key controleren tegen een verwachte waarde. files_external controleert de host
     key niet zonder ingelogde gebruiker (nextcloud/server#14108; getest op NC 32 en 35: occ en cron
     accepteren elke key). Per locatie alle SHA-256-fingerprints van de server vastleggen (NC 32 krijgt
     de RSA-key, NC 35 de Ed25519-key van dezelfde Storage Box), via `readHostKeys()` aanbieden zodat de
     controle vóór `login()` gebeurt.
     **Werking (besluit 2026-11-25):** fingerprint ingevuld → controleren, en niet verder gaan als hij
     niet klopt (duidelijke fout met verwachte en ontvangen fingerprint). Geen fingerprint → gewoon
     doorgaan, zoals nu (geen trust on first use). Bij het aanmaken of testen van een verbinding de
     vraag "Host key vastleggen?" met de fingerprints van de server; vastleggen bij het aanmaken geeft
     geen notificatie. Wijzigt een beheerder een vastgelegde fingerprint (nieuwe key geaccepteerd) of
     verwijdert iemand er een (bijv. om een back-up toch door te laten gaan), dan krijgen alle
     beheerders een Nextcloud-notificatie (geen mail, zie uitgangspunten), zodat ze kunnen nagaan of
     dat verwacht was of een MITM-aanval. Locatie zonder fingerprint: rustige hint "host key not
     pinned" op de beheerpagina en in `occ backup:status`, niets blokkeert.
     Ons voorstel voor files_external zelf staat in #14108: centrale opslag van host keys (alleen het
     systeem schrijft) en een optionele fingerprint in de verbindingsgegevens.
  3. **Na 1.1.1 (week van 7 dec): PR bij nextcloud/server voor files_external**, voorstel (b): een
     optioneel veld `host_key_fingerprint` (SHA-256, één of meer) in de SFTP-verbinding, gecontroleerd
     vóór `login()`; zonder veld verandert er niets. Met de testopstelling (twee SFTP-servers onder één
     naam) als bewijs. Eerst de review-ronde. NG Backup geeft de fingerprint aan files_external door
     zodra een Nextcloud-versie dat veld heeft.
- **Bevindingen DR-test op PVE02 (2026-10-17, snapshot van nc01, 1 TB, AIO → gewone NC 34 met
  PostgreSQL 18)** — voor **1.0.0-rc.2**:
  1. Tabellen van apps die bij de backup **niet aanstonden** (restanten: Deck, ONLYOFFICE,
     AppAPI, een archief-app) blokkeren de restore met één tabelnaam per poging. Standaard
     overslaan met één waarschuwing per app; optie om ze toch terug te zetten.
  2. Alle ontbrekende apps en tabellen **vooraf in één lijst**, per app benoemd (nu één per poging,
     ook voor uitgeschakelde standaard-apps zoals `admin_audit`).
  3. `--skip-missing-apps`; `nextcloud-aio` standaard overslaan (bestaat buiten AIO niet), zodat
     AIO → gewone Nextcloud werkt.
  4. `--install-apps`: ontbrekende apps uit de app store installeren.
  5. Apps buiten de app store (eigen builds, `side_menu`, `nextcloud-aio`): documenteren; later
     eventueel `custom_apps` meenemen in de backup.
  6. Tabellen van een app die wél aanstond maar die hun tabel later zelf maakt (Memories:
     `memories_planet_geometry`) netjes afhandelen.
  7. `backup:target:add` zonder sleutel verwijst naar `key:init`; als er al een repository staat,
     moet het naar `key:import <kit>` wijzen.
  8. `backup:target:add` toont geen voortgang bij het ophalen van de index (27.582 bestanden).
  9. `backup:target:remove` laat de index-cache van die locatie in de database staan; opruimen,
     ook bestaande wezen.
  10. Snapshot-meta uitbreiden: ook geïnstalleerde maar uitgeschakelde apps, met per app of hij
      uit de app store komt; `occ backup:apps <locatie> <snapshot>` toont de lijst leesbaar
      (geen platte tekst op de locatie: dat lekt welke apps/versies er draaien).
  11. **Tabelstructuur meedumpen** (kolommen, typen, indexen, primary key), zodat de restore een
      ontbrekende tabel zelf aanmaakt met de gegevens erin. Lost restanten van oude apps op zonder
      ze over te slaan; een later opnieuw geïnstalleerde app vindt zijn oude gegevens terug.
  12. **Foreign keys**: de restore zet tabellen op alfabet terug; `oc_mail_accounts` verwijst naar
      `oc_mail_mailboxes` en PostgreSQL weigert (fk_61a7e87f59a77cdc). Iedereen met Mail loopt hier
      vast. Oplossing: in de juiste volgorde terugzetten (afhankelijkheden eerst), of de controle
      tijdelijk uitzetten en na afloop terugzetten en controleren. In de test: 15 FK's (alle van
      Mail) tijdelijk verwijderd en na de restore teruggezet: alle 15 geldig op de teruggezette
      data, dus "uitzetten, terugzetten, achteraf controleren" werkt.
  13. **SFTP-restore over een lange lijn is traag**: 0,75 MiB/s vanaf Hetzner naar Canada (RTT 122 ms),
      terwijl OpenSSH `sftp` 16,6 MiB/s haalt. De SFTP-stream van files_external (phpseclib) wacht na
      elk klein blok op antwoord. Oplossing: pack-ranges bij SFTP met phpseclib's eigen `get()`
      (veel verzoeken tegelijk) lezen in plaats van via de stream, zoals bij S3. 1 TB duurt nu ~2 weken.
      Na meten: de grootste oorzaak was het netwerk (cubic, zie 14): met BBR gaat de restore van 0,75
      naar 2,3 MiB/s, een hele pack lezen 4-5 MiB/s. Meer verzoeken in één stream (DEPTH 16/32) gaf geen
      duidelijke winst. Verder komen vraagt meerdere verbindingen tegelijk: naar **1.1.0**.
  14. **Uploaden over een lange lijn**: backup naar OVH S3 Warschau vanaf Canada (RTT 114 ms) haalt
      ~1 MiB/s met één pack tegelijk; `aws s3 cp` (multipart, parallel) 6 MiB/s. Meerdere packs tegelijk
      uploaden of S3 multipart. Minder dringend dan 13 (restore).
      Oorzaak netwerk (met Sysop): pakketverlies trans-Atlantisch + cubic in de VM; met BBR gaat één
      PUT van 2,4 naar 7,5 MiB/s, ng_backup van ~1 naar ~1,6 MiB/s (rest = serieel lezen/uploaden).
      Tip over BBR in de README gezet. Let op: PVE02 staat in Canada; een restore in de EU gaat sneller.
  15. DR-document: in het Docker-voorbeeld "je containernaam" (`docker ps`) i.p.v. `nextcloud`.
  16. Grote restore (VM 980, snapshot aa7cce8d van de Storage Box) stopte na 22 uur met
      `Not found: packs/26/2642ef39…`. Oorzaak: de wekelijkse opruiming van nc01 (zo 18-10) heeft
      dat pakket tijdens de restore omgepakt (blob staat nu in `389567b7…`); de herstelserver had de
      index van vóór de opruiming. Productie heel: `backup:verify` op nc01 OK (150.639 bestanden,
      316.830 blobs). Opgelost in rc2: bij een mislukte pakketlezing de index herladen en de blob
      lezen waar hij nu staat (test `testRestoreFollowsPacksRepackedByAnotherServer`).
  **Kleine DR-test met rc2 (2026-10-18), volautomatisch geslaagd:** bron VM 981 (NC 34, PostgreSQL,
  51 GB, Mail met gesynct account, Deck uitgeschakeld, Calendar/Contacts, admin_audit) → OVH S3 →
  verse VM 982 met alleen de DR-gids en `--install-apps`: apps vanzelf geïnstalleerd, 10 Deck-tabellen
  aangemaakt, 15 FK's in orde, 23.519/23.519 checksums gelijk, agenda/contact/mail/bord terug.
  Restore 1 u 47 vanuit Warschau naar Canada (met BBR). Lokaal slaagt de test ook op SQLite en MariaDB.
  **Daarna verplicht:** een tweede volledige restore op een verse VM, alleen met de HOWTO en de
  nieuwe opties, zonder handwerk. Pas als die in één keer slaagt: 1.0.0.

- **Later (geen versie):** optie om de sleutel niet op de locatie op te slaan (kit is dan de enige
  kopie; uitdrukkelijke waarschuwing). Primaire object storage en External-storage-koppelingen
  meenemen via de opslaglaag (§3.4; nu niet ondersteund, zie README "Known limitations").
- **Besloten (2026-12-13):** de bevestigingscode van de kit blijft.

Doorgeschoven naar **v1.3.0** (fase 3, niet meer fase 2): in-place volledige restore
(eigen restore-modus i.p.v. onderhoudsmodus). Zelfbediening voor gebruikers (eigen bestanden
terugzetten vanuit de Files-app) staat sinds 2026-12-01 onder "Later", met eisen: zie het overzicht
per versie.

**Let op (ontdekt 2026-10-05):** Nextcloud's eigen `info.xsd` staat voor `<version>` alleen
`[0-9]+(\.[0-9]+){0,2}` toe — geen `-alpha`/`-beta`/`-rc`-achtervoegsel. De stabiliteitsaanduiding
uit deze tabel gaat dus niet in `info.xml` (dat blijft gewoon oplopend, bijv. `0.1.0`), maar in de
git-tag (`v0.1.0-alpha.1`), de GitHub/Gitea release (gemarkeerd als pre-release) en de CHANGELOG.

## Bijlage: lessen uit nextcloud/backup (test NC34, 2026-10-01)

- Externe programma's (`pg_dump`) en extensies (`pgsql`, `mysqli`) → onbruikbaar op standaard/hosted.
- Crash tijdens backup/restore laat de instantie in onderhoudsmodus; occ-commando's van de app
  zijn dan niet beschikbaar.
- Hele chunks in het geheugen (`ZipArchive::getFromName()` als bestaan-check) → OOM bij restore.
- Bij een fout eindeloos "opnieuw proberen?" zonder invoer → hangende restore.
- Backupt de hele webroot + apps → groot en traag; restore alleen via occ in meerdere stappen.
- Herbruikbaar als idee: checksums + metadata per herstelpunt, AES-GCM/sodium, differentiële backups.
