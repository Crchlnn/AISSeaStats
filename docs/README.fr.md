# AISSeaStats — guide rapide

Statistiques longue durée pour une station [AIS-catcher](https://github.com/jvde-github/AIS-catcher), façon SkyStats : navires vus par heure, jour et mois, top routes sur une carte, top navires, navires remarquables (militaires, secours, grande plaisance, matières dangereuses, très grands navires, pavillons rares, liste de surveillance), flotte par type et pavillon, portée par direction, et une fiche navire avec photo au clic. Depuis la 1.1.0 : navires vus par tranche de distance, jours de propagation exceptionnelle et navires les plus lointains, habitués (temps entre deux passages), heures d'affluence et réception de la station heure par heure. En 1.1.1 : tranche de distance de chaque navire dans la liste d'une barre, navire, date et heure de chaque record de portée. En 1.1.3 : carte de densité du trafic (heatmap des trajets), avec la portée par direction depuis la 1.1.4. En 1.1.5 : routes tracées le long de leur trajet réel le plus typique. En 1.2.0 : capteurs Home Assistant par MQTT, alertes navires et résumés quotidiens ou hebdomadaires, constellation des destinations et réseau des ports (avec zoom), noms des ports UN/LOCODE, records, signal et distance, étiquettes cliquables pour filtrer les navires remarquables.

![Page de statistiques : chiffres clés, navires vus par heure, top routes et destinations déclarées](screenshots/overview.png)

<p>
  <img src="screenshots/vessel-card.png" alt="Fiche navire : identité, trace sur la carte, passages récents" width="49%">
  <img src="screenshots/fleet-range.png" alt="Top navires, flotte par type et pavillon, portée par direction" width="49%">
</p>

<p>
  <img src="screenshots/constellation.png" alt="Constellation : destinations déclarées par les navires autour de la station, avec leurs types" width="49%">
  <img src="screenshots/constellation-ports.png" alt="Constellation, vue Ports : ports reliés par les changements de destination des navires, flèches dans le sens du trajet" width="49%">
</p>

![Habitués, heures d'affluence par jour et heure, réception de la station heure par heure (thème sombre, interface anglaise)](screenshots/new-stats.png)

<p>
  <img src="screenshots/distance-bands.png" alt="Navires vus par jour, par tranche de distance, sur téléphone" width="49%">
  <img src="screenshots/range-furthest.png" alt="Portée par direction et navires les plus lointains avec jour et direction, sur téléphone" width="40%">
</p>

## Prérequis

| | Minimum | Recommandé |
| --- | --- | --- |
| Machine | Linux 64 bits : Raspberry Pi 4 ou 5 sous **Raspberry Pi OS 64 bits**, ou toute machine amd64 | Pi 4 (2 Go et plus) ou Pi 5 |
| Mémoire disponible | 512 Mo | 1 Go |
| Disque libre | 1 Go | 2 Go, idéalement sur SSD plutôt que carte SD |
| Docker | Docker Engine avec le plugin Compose | dernière version stable |
| AIS-catcher | 0.29 ou plus récent, joignable par le réseau | dernière version |

Les systèmes 32 bits (`armv7l`, `armv6l`) ne sont pas pris en charge : l'image officielle MariaDB n'existe qu'en 64 bits.

Vérifications avant installation :

```sh
uname -m                  # doit afficher aarch64 ou x86_64
docker compose version    # doit afficher une version
free -h                   # colonne « available »
df -h .                   # colonne « Avail »
```

Pas encore de Docker ? `curl -fsSL https://get.docker.com | sh`, puis `sudo usermod -aG docker $USER` et reconnectez-vous.

`install.sh` refait ces vérifications et s'arrête avec un message clair s'il manque quelque chose.

## Installation

```sh
git clone https://github.com/Crchlnn/AISSeaStats.git
cd AISSeaStats
./install.sh
```

Le script télécharge l'**image toute prête** (Raspberry Pi 64 bits et PC, environ une minute), crée `.env` avec des mots de passe aléatoires et démarre trois conteneurs : `db`, `app` et `worker`. Si l'image ne peut pas être téléchargée, il la construit sur la machine.

Vous préférez construire l'image vous-même ? `./install.sh --build`. **Comptez alors 5 à 10 minutes sur un Raspberry Pi** (6 min 30 mesurées sur un Pi 4), 1 à 2 minutes sur un PC : les extensions PHP sont compilées une fois. Les deux façons donnent le même résultat et peuvent être échangées à tout moment (voir [Mettre à jour](#mettre-à-jour)).

Ouvrez ensuite `http://<ip-du-pi>:8095`. L'assistant demande le **code d'installation** affiché à la fin d'`install.sh` (aussi dans `docker compose logs app`, ou avec `docker compose exec app php bin/setup-code.php`) : seule la personne qui gère le serveur peut devenir administrateur. Il demande ensuite le nom et la position de la station, le fuseau, la langue et un mot de passe d'administration, puis affiche le **jeton** et la ligne à ajouter à AIS-catcher.

**Sans Git**, avec la seule image toute prête :

```sh
mkdir aisseastats && cd aisseastats
curl -fsSLO https://raw.githubusercontent.com/Crchlnn/AISSeaStats/main/docker-compose.yml
curl -fsSL https://raw.githubusercontent.com/Crchlnn/AISSeaStats/main/.env.example -o .env
nano .env                  # mettez de longues valeurs aléatoires dans DB_PASSWORD et DB_ROOT_PASSWORD
docker compose up -d
docker compose exec app php bin/setup-code.php   # le code demandé par l'assistant
```

**Image toute prête** : `ghcr.io/crchlnn/aisseastats`, pour `linux/arm64` (Raspberry Pi 4/5 sous système 64 bits) et `linux/amd64`, publiée automatiquement par GitHub Actions à chaque version. Étiquettes : `latest` (dernière version, par défaut), `1` (toutes les versions 1.x, nouveautés comprises, jamais une 2.0), `1.1` (corrections de la 1.1 seulement), `1.1.2` (exactement cette version), `1.2.0-beta.1` (version de test : seulement cette étiquette exacte, jamais `latest`, `1` ni `1.2`) ; pour en fixer une, mettez par exemple `AISSEASTATS_VERSION=1.1` dans `.env`. Les évolutions de la base s'appliquent au démarrage du conteneur : un outil de mise à jour automatique (Watchtower ou équivalent) qui télécharge la nouvelle image et redémarre `app` et `worker` fonctionne avec vos données. Les mises à jour s'installent alors sans vous : gardez une sauvegarde, ou fixez une étiquette pour choisir le moment.

## Brancher AIS-catcher

### Mode « managed » (interface web)

Dans AIS-catcher : **Output → HTTP → ajouter une sortie**, puis :

| Champ AIS-catcher | Valeur |
| --- | --- |
| Description | libre, par ex. `AISSeaStats` |
| Link | vide |
| URL | `http://<ip-du-pi>:8095/ingest.php` |
| Interval | `15` |
| ID | facultatif : nom de la station, visible dans le journal d'ingestion |
| Credentials | `aisseastats:<jeton>` |
| Protocol | `AISCATCHER` (valeur par défaut) |
| Gzip | activé |
| Response | au choix (activé : la réponse d'AISSeaStats apparaît dans le journal d'AIS-catcher) |
| Unique / Downsample Position | désactivés |

Laissez **Active** coché et **enregistrez avec l'icône de disquette** en haut à droite : tant que « You have unsaved changes » est affiché, rien n'est pris en compte.

L'assistant peut aussi pré-remplir le nom et la position de la station depuis le `config.json` d'AIS-catcher (lu dans le navigateur, jamais envoyé).

### Ligne de commande ou service

Ajoutez ces options à votre commande AIS-catcher existante (ne lancez pas la ligne seule) :

```
-M DTM -H http://<ip-du-pi>:8095/ingest.php interval 15 gzip on userpwd aisseastats:<jeton> id MaStation
```

Gardez `-M DTM` (signal, horodatage, pays du pavillon) : sans lui, le pavillon est déduit du MMSI et le niveau de signal n'est pas enregistré.

### Quelle adresse mettre ?

AIS-catcher tourne en général dans son propre conteneur Docker : `localhost` et `127.0.0.1` y désignent ce conteneur, pas AISSeaStats. Utilisez :

- l'adresse IP du Pi, par ex. `http://192.168.1.20:8095/ingest.php`, ou
- son nom dans votre DNS local (Pi-hole, box), **sans `.local`**, par ex. `http://monpi:8095/ingest.php`.

Les noms en `.local` (mDNS/Bonjour) marchent souvent dans le navigateur, mais pas depuis un conteneur Docker.

Les premiers chiffres arrivent dans la minute. Les routes apparaissent quand un navire a quitté la zone de réception depuis 2 h.

### ShipFeeder

[ShipFeeder](https://github.com/sdr-enthusiasts/docker-shipfeeder) (le conteneur sdr-enthusiasts qui fait tourner AIS-catcher et alimente les agrégateurs) envoie nativement vers AISSeaStats, grâce à [@kx1t](https://github.com/kx1t) :

1. Installez AISSeaStats comme ci-dessus, jusqu'à la page d'installation (`/setup.php`).
2. Sur la machine ShipFeeder, affichez la configuration d'AIS-catcher et collez-la dans la case d'import de la page d'installation (elle remplit le nom et la position de la station) :
   ```sh
   docker exec -it shipfeeder cat /run/aiscatcher/config.json
   ```
3. À l'écran suivant, copiez le jeton d'ingestion et ajoutez-le à l'environnement du conteneur ShipFeeder : `AISSEASTATS_FEEDER_KEY=<jeton>` (voir le README de ShipFeeder pour la variable d'adresse).
4. Recréez le conteneur : `docker compose up -d shipfeeder --force-recreate`.

## Mettre à jour

Vos statistiques sont conservées : elles sont dans le volume Docker `aisseastats_db-data`, et vos réglages dans la base et dans `.env`, que ni Git ni la mise à jour ne touchent. Les évolutions de la base s'appliquent automatiquement au démarrage.

```sh
cd AISSeaStats                                    # le dossier d'installation
git pull                                          # récupère la nouvelle version (doc, docker-compose.yml)
docker compose pull && docker compose up -d       # image toute prête : téléchargement et redémarrage
```

ou, pour construire l'image sur votre machine comme avant :

```sh
cd AISSeaStats
git pull
docker compose up -d --build                      # reconstruit et redémarre
```

Les deux façons s'utilisent sur la même station, une mise à jour avec l'une, la suivante avec l'autre : elles donnent le même nom à l'image et utilisent les mêmes données. Une installation antérieure à la 1.1.2 construisait une image nommée `aisseastats:local` ; elle ne sert plus et peut être supprimée avec `docker image rm aisseastats:local`.

Rechargez ensuite la page (Ctrl+F5 / Cmd+Maj+R si l'affichage n'a pas changé). La version figure en bas de page, les nouveautés dans l'[historique des versions](#historique-des-versions).

- **Par prudence, faites une sauvegarde avant** (commande ci-dessous) : la mise à jour ne supprime rien, mais une sauvegarde ne coûte rien.
- **Un MariaDB plus récent** : `docker-compose.yml` utilise `mariadb:11`. Si vous utilisez une image plus récente (indiquée dans un `docker-compose.override.yml`), MariaDB met à jour ses tables système tout seul au démarrage depuis la 1.2.2 (`MARIADB_AUTO_UPGRADE`, après les avoir sauvegardées). Ne revenez jamais à une version majeure plus ancienne sur le même volume : restaurez plutôt une sauvegarde.
- **`git pull` refuse** (« your local changes would be overwritten ») : vous avez modifié un fichier suivi. `git stash`, puis `git pull`, puis `git stash pop` pour récupérer votre modification ; vos données ne sont pas concernées.
- **Revenir à une version précédente** : mettez `AISSEASTATS_VERSION=1.1.1` (par exemple) dans `.env` puis `docker compose pull && docker compose up -d`, ou `git checkout v1.1.1` puis `docker compose up -d --build`. Les évolutions de la base ne sont pas annulées : préférez restaurer une sauvegarde faite avant la mise à jour.
- Seul `docker compose down -v` efface les données (le `-v` supprime le volume).

**Tester une bêta.** Les versions de test ne sont publiées que sous leur étiquette exacte : les utilisateurs de `latest` ne les reçoivent jamais. Pour en essayer une : `git fetch --tags && git checkout v1.2.0-beta.1`, mettez `AISSEASTATS_VERSION=1.2.0-beta.1` dans `.env`, puis `docker compose pull && docker compose up -d` (ou `docker compose up -d --build`). Pour revenir aux versions publiées : `git checkout main && git pull`, videz `AISSEASTATS_VERSION`, puis `docker compose pull && docker compose up -d`. Les évolutions de la base d'une bêta restent (elles ne font qu'ajouter des tables) : une sauvegarde avant est une bonne idée.

## Historique des versions

La plus récente en premier. Détail, corrections et évolutions de la base pour chaque version : [CHANGELOG.fr.md](CHANGELOG.fr.md) (français) · [CHANGELOG.md](../CHANGELOG.md) (English).

| Version | Date | Nouveautés |
|---|---|---|
| 1.3.4 | 15/12/2026 | **Analyse et nettoyage des données** dans Admin → Données : pointes de portée, positions trop lointaines, MMSI fantômes et navires qui sautent, montrés d'abord et supprimés seulement après confirmation, avec des seuils pour une rivière ou une côte ; **MMSI exclus**, refusés dès l'arrivée (issue #13) ; détection de plusieurs sites qui alimentent un même AISSeaStats ; corrections de l'espagnol par Victor R. (PR #12) |
| 1.3.3 | 11/12/2026 | Courbe de tendance sur le graphique Navires vus : moyenne sur 7 jours des navires par jour, sans aujourd'hui (pas fini) ni les jours sans aucun message (récepteur coupé), pour qu'une panne ne ressemble pas à une baisse du trafic (issue #11) |
| 1.3.2 | 09/12/2026 | Sélection de zone sur la carte Top routes pour l'admin : tracer un rectangle et copier ses coordonnées, pour la carte communautaire d'AIS-catcher (contribution de @Phil353556, PR #10) ; traductions néerlandaise et espagnole améliorées (@kx1t, PR #9) |
| 1.3.1 | 03/12/2026 | **Sept langues** avec un menu de langue sur chaque page (catalan, anglais GB et US, espagnol, français, néerlandais, portugais du Brésil ; contribution de @kx1t, PR #7) ; **composition de la flotte** en anneaux (pavillons et types) ; explorateur de passages de 50 à 2 000 lignes par page, avec un numéro de ligne où sauter ; avis de nouvelle version pour l'admin ; la carte de densité ne dézoome plus à cause de quelques cases lointaines erronées (et l'admin peut les supprimer) ; après un enregistrement, l'admin revient sur sa carte ; erreurs du récepteur plus claires et mise en place pas à pas de l'API d'AIS-catcher |
| 1.3.0 | 02/12/2026 | Trois onglets : statistiques, **explorateur de passages** (filtres, trace de chaque passage) et **santé de la station** (messages par canal, état du récepteur, bruit de fond, écrêtage et décalage de fréquence lus dans l'API web d'AIS-catcher, GPS) ; cartes repliables ; **port public** facultatif qui ne sert jamais l'admin ; **une langue = un fichier** (TRANSLATING.md) ; **station mobile** ; les messages en échec sont renvoyés ; installation avec ShipFeeder |
| 1.2.4 | 01/12/2026 | Drapeau en emoji à côté du code pays dans les alertes navires (contribution de @dziban303, PR #6), et devant les navires cités dans les résumés quotidiens et hebdomadaires |
| 1.2.3 | 26/11/2026 | Correction : `docker compose -f docker-compose.yml -f docker-compose.hardened.yml` était refusé depuis la 1.2.2 (options répétées) ; le fichier est maintenant vide, gardé pour les anciennes commandes |
| 1.2.2 | 26/11/2026 | Des données fiables : un message invalide est écarté seul (avec sa raison dans l'admin), un message en retard n'écrase plus un nom plus récent et ne fait plus reculer la fin d'un passage, supprimer un navire efface aussi ses records de portée, « Effacer les données » efface vraiment tout ; téléchargements (navires, statistiques par jour, portée en GeoJSON ; passages et traces pour l'admin) ; liste d'un port dans le réseau des ports, « 300 NM et au-delà » dans signal et distance, date du record de vitesse ; MQTT nettoie ses anciens sujets après un renommage ; conteneurs durcis par défaut et mises à jour de MariaDB gérées au démarrage |
| 1.2.1 | 13/11/2026 | Les pousseurs et remorqueurs n'ont plus l'étiquette « très grand » (ils déclarent la longueur de leur convoi) ; navires connus de l'admin alignés sur la page, avec tous les émetteurs par catégorie (stations de base, aides à la navigation par type…) ; Home Assistant : le worker annonce « offline » à l'arrêt, délai « indisponible » réglable dans l'admin (3 min par défaut), statistiques long terme du record de portée ; exemple de tableau de bord par @Phil353556 |
| 1.2.0 | 27/10/2026 | Publication des nouveautés 1.2.0, avec les retours des testeurs : étiquettes cliquables pour filtrer les navires remarquables (ticket #4), zoom dans la constellation, noms des ports UN/LOCODE à la demande (NLRTM → Rotterdam), « FOR ORDERS » n'est plus une destination, vitesses plausibles seulement dans les records, boutons lisibles en thème sombre, `bin/reset-admin.php` et installation de Mosquitto documentés (ticket #5) |
| 1.2.0-beta.1 | 23/10/2026 | Version de test. Capteurs Home Assistant par MQTT ; alertes navires (liste de surveillance, militaire, détresse, record de portée…) et résumés quotidiens ou hebdomadaires sur ntfy, Telegram, webhook, e-mail ou MQTT, avec heures calmes et canaux par type ; constellation des destinations et réseau des ports ; records ; signal et distance ; adresse publique pour les liens des alertes ; durcissement (temps limite des requêtes de l'API publique, vérifications de l'image, test de bout en bout de la pile Docker, [Exposer sur Internet](#exposer-sur-internet)) |
| 1.1.6 | 21/10/2026 | Corrections de la revue de sécurité : tentatives de connexion limitées, code d'installation à usage unique, photos cherchées seulement pour les navires reçus, envois refusés non journalisés, `INGEST_ALLOW` strict, worker sans root, option d'arrondi de la position publiée, expiration des sessions admin |
| 1.1.5 | 15/10/2026 | Top routes tracées le long de leur trajet réel le plus typique au lieu d'une ligne droite (fleuves, chenaux), flèches de même taille à tous les zooms ; plus de longueur minimale pour le mot de passe d'administration |
| 1.1.4 | 13/10/2026 | Carte de densité : portée de la période et record absolu de portée tracés par direction, chacun masquable ; historique calculé environ 5 fois plus vite après une mise à jour, avec son avancement affiché |
| 1.1.3 | 13/10/2026 | Correction : un lot d'AIS-catcher pouvait être perdu avec MariaDB 11.8 (« Record has changed since last read », ticket #2), désormais réessayé ; carte de densité du trafic sous la carte des routes (ticket #3) |
| 1.1.2 | 10/10/2026 | Image toute prête documentée et utilisée par défaut (`docker compose pull`), construction locale toujours possible ; top navires et habitués : 10, 20, 50 ou 100 par page, avec pages ; liste des navires d'une barre : tri par distance et filtre par tranche de distance |
| 1.1.1 | 10/10/2026 | Liste des navires d'une barre du graphique : carré de couleur de la tranche de distance de chaque navire, sa distance et les totaux par tranche ; infobulle du graphique de portée : navire, date et heure de chaque record ; heure du record dans les navires les plus lointains |
| 1.1.0 | 10/10/2026 | Graphique des navires par tranche de distance ; jours de propagation exceptionnelle et navires les plus lointains ; habitués et temps entre deux passages ; heures d'affluence (jour × heure) ; réception de la station heure par heure |
| 1.0.0-beta.8 | 06/10/2026 | Capture de débogage aussi écrite dans un fichier JSON Lines daté (contribution de @Phil353556) ; lien aiscatcher.org sur la fiche navire à la place de MarineTraffic, dont les liens ne fonctionnent plus |
| 1.0.0-beta.7 | 30/09/2026 | Capture de débogage des messages bruts dans l'admin ; explication quand le nom d'un navire n'a pas été reçu ; graphiques 30/90 jours sur toute la période |
| 1.0.0-beta.6 | 30/09/2026 | Alertes quand la réception s'arrête puis revient : ntfy, Telegram, webhook (Discord, Slack, Gotify, Home Assistant…) et e-mail, avec bouton de test ; URL heartbeat facultative pour détecter une station éteinte ; type des péniches tiré des données AIS Inland ; taille de la base plus claire dans l'admin |
| 1.0.0-beta.5 | 30/09/2026 | Dictionnaire des destinations dans l'admin (ex. `SAINT-MALO, ST-MALO, FR SML` → `FRSML`) ; destinations sans signification (`0`, `Q`…) affichées « Inconnue » ; clic sur une barre du graphique des navires pour en voir la liste ; portée maximale portée à 1 500 NM par défaut (propagation troposphérique), les positions lointaines devant être confirmées pour établir un record |
| 1.0.0-beta.4 | 30/09/2026 | Un seul sélecteur de période pour toute la page, mémorisé ; actualisation automatique ; clic sur un type, un pavillon, une route ou une destination pour lister ses navires ; barres de flotte lisibles sur téléphone ; vos propres photos de navires, puis Wikimedia Commons / Wikidata ; installation pré-remplie depuis le `config.json` d'AIS-catcher ; corrections de la carte « Access blocked » et des graphiques vides |
| 1.0.0-beta.3 | 29/09/2026 | Pavillon déduit du MMSI ; « pavillon rare » seulement à partir de 100 navires connus ; instructions AIS-catcher plus claires |
| 1.0.0-beta.2 | 29/09/2026 | Correction de « Invalid form token » sous Docker ; durée d'installation indiquée ; vérification mémoire et disque dans `install.sh` |
| 1.0.0-beta.1 | 29/09/2026 | Première version de test |

## Essayer avec des données simulées

```sh
docker compose exec app php bin/simulate.php --hours 72
docker compose exec app php bin/reset-data.php --yes    # pour repartir de zéro ensuite
```

## Commandes utiles

Lancez les commandes `docker compose` depuis le dossier d'installation (celui qui contient `docker-compose.yml`) ; ailleurs, elles répondent « no configuration file provided ». Depuis n'importe quel dossier, utilisez le nom du conteneur : `docker exec -it aisseastats-app-1 php bin/reset-admin.php` (le nom commence par celui du dossier d'installation, voir `docker ps`).

| Action | Commande |
| --- | --- |
| Mettre à jour (image toute prête) | `git pull && docker compose pull && docker compose up -d` |
| Mettre à jour (construite ici) | `git pull && docker compose up -d --build` |
| Sauvegarder | `docker compose exec db sh -c 'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" aisseastats' \| gzip > aisseastats.sql.gz` |
| Restaurer | `gunzip -c aisseastats.sql.gz \| docker compose exec -T db sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD" aisseastats'` |
| Journaux | `docker compose logs -f app worker` |
| État | `docker compose ps` |
| Mot de passe admin perdu | `docker compose exec app php bin/reset-admin.php` |
| Arrêter (données conservées) | `docker compose down` |
| Tout supprimer | `docker compose down -v` |

## Nouveautés 1.3.4

- **Analyse des données** (Admin → Données → *Analyser les données*) : une fenêtre qui ne fait que lire ; rien ne change tant que vous n'avez pas coché ce qu'il faut supprimer et confirmé, et la suppression se fait en une fois (tout ou rien). Faites un export avant si vous voulez une copie (Admin → Exports).
  - **Pointes de portée** : un record très au-dessus de la portée habituelle de sa direction et des 3 directions de chaque côté (la portée habituelle est le 90e centile des records quotidiens de la direction). Une direction le long d'une rivière garde sa grande portée ; un record isolé qui pointe loin au-dessus des terres ressort. Le supprimer rend aussi inconnues les distances de ce navire ce jour-là, à cette valeur ou au-delà, et retire ses positions concernées.
  - **Positions trop lointaines** : au-delà d'une distance en NM, proposée d'après vos données (la distance maximale quotidienne de 99 % des jours-navire, ×1,5 en rivière, ×2 en côte) et modifiable ; la fenêtre compte les records, jours-navire, positions, entrées de densité et passages concernés.
  - **MMSI fantômes** : entendus au plus deux fois, sur un seul jour, il y a plus d'un jour (en général un message corrompu) ; stations de base et aides à la navigation exclues, ainsi que les navires nommés sauf si vous les incluez.
  - **Navires qui sautent** : le plus de positions écartées sur 30 jours (vitesse impossible, au-delà de la portée maximale ; comptées depuis la 1.3.4) ; cochez *Exclure* pour les supprimer et refuser leurs messages désormais.
  - Après une suppression, les navires et la distance maximale de chaque heure et jour touchés sont recalculés : les graphiques restent justes.
- **Environnement de la station** (Admin → Station : côte ou mer, rivière, canal ou lac, ou automatique, deviné d'après les bateaux fluviaux et les distances habituelles) : il règle les seuils. En rivière, les grandes distances sont fausses ; en côte, la réception peut porter loin au-dessus de la mer, une pointe doit ressortir davantage, et les jours de propagation exceptionnelle ne sont pas touchés. Une **station mobile** n'a droit qu'aux contrôles par MMSI. Quand les envois viennent de **plusieurs endroits** à plus de 2 NM les uns des autres (position d'AIS-catcher, 30 derniers jours), les distances, mesurées depuis une seule position, seraient fausses pour les autres sites : les contrôles de distance sont désactivés et les sites sont listés.
- **MMSI exclus** (Admin → MMSI exclus, issue #13) : les messages de ces MMSI sont refusés dès l'arrivée (comptés comme « exclus » dans les messages écartés). À l'ajout, une case permet de supprimer aussi ce qui est déjà enregistré ; *Réautoriser* le retire de la liste.
- **Espagnol** : corrections de Victor R. (via @kx1t).

## Nouveautés 1.3.3

- **Tendance du trafic** : sur 7, 30 et 90 jours, une ligne trace la moyenne sur 7 jours des navires vus par jour, par-dessus les barres. Une moyenne sur 7 jours lisse le rythme de la semaine (moins de trafic le week-end, ferries certains jours). Aujourd'hui, pas encore fini, n'y entre pas, ni les jours sans aucun message (récepteur coupé) : une panne interrompt la ligne au lieu de la faire plonger. Elle commence dès qu'au moins 4 des 7 derniers jours ont été reçus. Un clic sur « Moyenne sur 7 jours » dans la légende la masque ; la bulle d'une barre donne sa valeur. Sur 48 h (par heure) et sur 1 an ou Tout (par mois), pas de ligne.

## Nouveautés 1.3.2

- **Sélection de zone (admin seulement)** : sur la carte Top routes, *Sélectionner une zone*, puis tracez un rectangle (4° sur 4° au plus) à la souris et validez d'un clic droit, ou d'un doigt et relâchez. Les coordonnées ouest, sud, est et nord s'affichent et *Copier les coordonnées* les copie sous la forme `ouest,sud,est,nord` demandée par la carte communautaire d'AIS-catcher. Contribution de @Phil353556. Les visiteurs ne voient pas l'outil.
- **Traductions** néerlandaise et espagnole améliorées par @kx1t.

## Nouveautés 1.3.1

- **Sept langues** : catalan, anglais (GB et US), espagnol, français, néerlandais et portugais du Brésil (toutes sauf l'anglais et le français par @kx1t). La langue réglée dans l'admin est celle de la station ; *Automatique* suit le navigateur de chaque visiteur. Le drapeau en haut de chaque page permet à un visiteur d'en choisir une autre : le choix est gardé dans ce navigateur (stockage local, sans cookie) et dans l'adresse (`?lang=nl-NL`). Une langue enregistrée avant la 1.3.1 (`fr`, `en`) est comprise comme `fr-FR`, `en-GB`.
- **Composition de la flotte** : deux anneaux sous le graphique des navires, les pavillons (les 8 plus vus, puis *Autres* et *Pavillon inconnu*) et les types de navires (mêmes catégories et couleurs que le reste de la page) des navires vus sur la période, chacun compté une fois ; stations de base et aides à la navigation exclues. Un clic sur une part liste ses navires.
- **Explorateur de passages** : 50, 100, 500, 1 000 ou 2 000 lignes par page (mémorisé dans ce navigateur). Le numéro de la première ligne affichée peut être saisi pour y aller directement (aussi dans Top navires et Habitués).
- **Carte de densité** : elle est cadrée sur le trafic, sans les quelques cases très au-delà de la meilleure portée de la station (positions fausses gardées avant la 1.2.2). Admin → Données les signale et *Les supprimer* les efface. Une station mobile est toujours cadrée sur toutes ses cases.
- **Avis de nouvelle version** : une fois par jour, le worker lit la liste des versions d'AISSeaStats sur GitHub (une requête anonyme à `api.github.com`, rien sur votre station n'est envoyé). Quand une version plus récente sort, la carte d'état de l'admin l'indique avec la commande de mise à jour, et une ligne en bas de la page des statistiques vous le signale (seulement si vous êtes connecté en admin ; les visiteurs ne la voient jamais). À désactiver dans Admin → Station : *Me prévenir quand une nouvelle version sort*.
- **Admin** : après un enregistrement, la page revient sur la carte enregistrée, avec son message dans la carte, au lieu du haut de la page.
- **Santé de la station** : « Aucun message dans la dernière minute » au lieu de tirets quand AIS-catcher n'a rien reçu pendant la dernière minute.

### Brancher l'API d'AIS-catcher, pas à pas

« Enregistrer et lire maintenant » dit tout de suite si AIS-catcher répond et, sinon, pourquoi : pas de clé ou mauvaise clé, API désactivée ou AIS-catcher trop ancien, adresse injoignable, ou un autre service sur ce port.

1. **AIS-catcher doit être récent** : v0.71 compilée le 27 novembre 2026 ou après (l'image `edge`, par exemple `ghcr.io/jvde-github/ais-catcher:edge`). Les versions plus anciennes n'ont pas `/api/v1/health`.
2. Dans l'interface web d'AIS-catcher, ouvrez **Settings → Services → Main** (le serveur web, ici sur le port 8119) et passez le curseur **API `/api/v1`** sur « ON ».
3. Un peu plus bas, ouvrez **Access → Keys** : ajoutez une clé nommée par exemple `aisseastats` et **notez-la tout de suite**, car elle disparaît ensuite. Puis **Save changes**. (En ligne de commande, `AIS-catcher -K` en crée une aussi.)
4. Dans l'admin d'AISSeaStats, carte **Récepteur** : mettez `http://<adresse d'AIS-catcher>:<port de l'interface web>` (par exemple `http://192.168.1.20:8119`) et la clé, puis **Enregistrer et lire maintenant**.

<img src="screenshots/aiscatcher-api.png" alt="AIS-catcher, Settings → Services → Main : API /api/v1 activée, et Access → Keys" width="70%">

<img src="screenshots/admin-receiver.png" alt="Admin d'AISSeaStats, carte Récepteur" width="70%">

- **Quel port ?** Celui de l'**interface web** (la carte), réglé avec `-N` ou dans Services → Main : souvent 8100, ou 8119 comme ci-dessus. Pas celui du **panneau de contrôle** (`-E`, souvent 8118) : il répond `401 authentication required` quelle que soit la clé.
- **Quelle adresse ?** Les conteneurs doivent la joindre : l'adresse réseau du Pi (`192.168.x.y`), pas `localhost` (dans un conteneur, `localhost` est le conteneur lui-même).
- **Vérifier depuis le Pi** : `curl -H "Authorization: Bearer <clé>" http://192.168.1.20:8119/api/v1/health` doit afficher un rapport JSON (`"stations": …`). `404` : API désactivée ou AIS-catcher trop ancien ; `401` : clé absente ou fausse, ou port du panneau de contrôle.
- **Gardez la clé pour vous** : elle n'est stockée que dans la base et n'est jamais réaffichée dans l'admin (laissez le champ vide pour la garder). Si elle a été collée quelque part en public, supprimez-la dans AIS-catcher et créez-en une autre.

## Nouveautés 1.3.0

- **Trois onglets** qui suivent tous la période choisie en haut : **Statistiques**, **Passages** et **Santé de la station**. Un lien peut ouvrir un onglet directement : `…/#passages`, `…/#health`. Dans l'onglet Statistiques, la flèche devant le titre de chaque carte la replie (mémorisé dans ce navigateur) ; « Afficher toutes les cartes » les fait toutes revenir.
- **Explorateur de passages** : tous les passages de la période, filtrés par type de navire, pavillon, zone (d'entrée ou de sortie : vos zones nommées, ou le secteur où le navire a été entendu en premier ou en dernier) et durée minimale, du plus récent, du plus long ou du plus lointain, 50 par page. Un clic sur un passage affiche son détail et sa trace sur une carte (à partir des positions conservées, 30 jours par défaut), entrée en vert et sortie en orange ; le nom ouvre la fiche du navire.
- **Santé de la station** : *Récepteur*, quand l'adresse web d'AIS-catcher est renseignée (Admin → Récepteur) : ce qu'AIS-catcher dit de son récepteur, lu chaque minute (`GET /api/v1/health`, AIS-catcher v0.71 compilé le 27 novembre 2026 ou après, voir ci-dessus) : état et contrôles (entrée, réception, débit, équilibre des canaux, gain, fréquence), messages de la dernière minute, part des canaux A et B, bruit de fond et écart à la médiane de la semaine, écrêtage, décalage de fréquence (ppm), chaque récepteur et le GPS, avec la version d'AIS-catcher et son décodeur envoyés avec chaque lot. *Messages par canal* : canaux A et B par heure avec le niveau de signal moyen. *Bruit de fond et écrêtage* : heure par heure, gardés 90 jours, pour comparer avant et après un changement de gain, d'antenne ou de filtre. *Réception de la station* : une case par heure (déplacée ici depuis le bas de la page).
- **Admin → Récepteur** : adresse web d'AIS-catcher (par exemple `http://192.168.1.20:8100`), clé d'API si vous en avez mis une, numéro de station (0 pour la première). L'adresse doit être joignable depuis les conteneurs d'AISSeaStats : l'adresse réseau du Pi, pas `localhost`. « Enregistrer et lire maintenant » montre tout de suite si AIS-catcher répond. La carte affiche aussi ce qu'AIS-catcher envoie avec chaque lot : version, décodeur, matériel (produit, numéro de série, réglages, visibles seulement dans l'admin). Home Assistant reçoit cinq capteurs de plus : état du récepteur, bruit de fond, écrêtage, décalage de fréquence et messages par minute.
- **Station mobile** (bateau, véhicule) : cochez *Station mobile* dans Admin → Station. La position envoyée par AIS-catcher avec chaque lot (son GPS, ou la position réglée dans AIS-catcher) déplace alors la station : distances, portée et directions sont mesurées depuis sa position du moment, et la position publiée la suit (arrondie si c'est choisi). Laissez désactivé pour une station fixe : la position GPS d'une station fixe est alors ignorée. Une station mobile publie où elle se trouve : pensez-y avant de rendre sa page publique.
- **Langues** : l'anglais et le français sont fournis ; tout fichier `lang/<code>.json` ajoute une langue aux menus et au choix automatique selon le navigateur. Un texte absent d'un fichier s'affiche en anglais. Pour traduire, voir [TRANSLATING.md](TRANSLATING.md) (en anglais).
- **Messages en échec renvoyés** : un message refusé par un canal ou resté sans réponse (alerte, alerte navire, résumé) est renvoyé après 1, 5, 15 et 60 minutes, puis abandonné ; ceux en attente sont listés sous le journal des messages.

## Nouveautés 1.2.2

- **Messages écartés** : chaque message est vérifié seul. Un message sans MMSI valide, vieux de plus de 400 jours ou mal formé est écarté, le reste du lot est gardé ; les positions au-delà de la portée maximale ou à une vitesse impossible aussi. La carte d'état de l'admin indique combien ont été écartés dans la dernière heure, par raison. Un message d'identité reçu en retard (après un plus récent, par exemple via un second récepteur) ne fait que compléter ce qui manque : il ne remplace jamais un nom, une destination ou une taille plus récents, et une position en retard ne fait plus reculer la fin d'un passage.
- **Supprimer des données** : *Supprimer un navire* efface un MMSI et tout ce qui le concerne : passages, positions, records de portée, changements de destination, alertes, messages capturés ; les nombres de navires et distances maximales par heure et par jour sont recalculés sans lui (une position lointaine aberrante ne reste plus en record). Sa photo ajoutée est conservée. *Effacer les données* vide toutes les tables collectées (navires, statistiques, passages, records, densité du trafic, niveaux de signal, historique des destinations, alertes envoyées, journaux) et garde réglages, zones, règles d'alerte et photos. `docker compose exec app php bin/reset-data.php --yes` fait de même en ligne de commande.
- **Téléchargements** : en bas de la page, les navires de la période choisie (CSV ou JSON : MMSI, nom, identifiants, type, pavillon, taille, destination, première et dernière réception, passages, jours vus, messages, distance maximale, vitesse maximale, étiquettes), les statistiques par jour (CSV ou JSON) et la portée de réception de la période et depuis le début (GeoJSON, à ouvrir dans QGIS, geojson.io ou uMap). Heures dans le fuseau de la station, distances en NM ; la portée est tracée autour de la position publiée de la station (arrondie si vous l'avez choisi). Dans l'admin, **Exports** : passages (CSV ou JSON) et traces des navires (GeoJSON, une ligne multiple par navire, nouvelle ligne après 30 minutes de silence), de 1 jour à tout l'historique conservé ; les traces sont faites des positions conservées (une par navire et par minute, 30 jours par défaut), 300 000 au plus par fichier. Ces deux exports demandent la session admin.
- **Constellation, vue Ports** : un clic sur un port liste les navires dont l'historique de destinations le contient, autant que la bulle en compte (avant, la liste montrait seulement les navires qui s'y rendaient encore).
- **Signal et distance** : la dernière tranche regroupe tout ce qui est reçu à partir de 300 NM ; son infobulle indique « ≥ 300 NM ».
- **Records** : la date du plus rapide est celle où la vitesse a été atteinte (enregistrée depuis la 1.2.2) ; le plus grand navire indique sa dernière réception.
- **Home Assistant** : après un changement de nom de la station ou de préfixe, le worker efface les messages conservés des anciens sujets (et les anciennes configurations de découverte quand le préfixe de découverte change ou que la découverte est désactivée) : Home Assistant ne garde plus d'entités en double ou mortes.
- **Photos** ajoutées dans l'admin : 500 au plus, 200 Mo au total, pour qu'elles ne remplissent pas la base et ses sauvegardes.
- **Docker** : les conteneurs sont durcis par défaut (le conteneur web ne garde que les privilèges utiles à ses serveurs, aucun conteneur ne peut en regagner) ; `docker-compose.hardened.yml` n'est plus nécessaire.

## Nouveautés 1.2.0

- **Constellation** : vue *Destinations* — la station au centre, autour les destinations déclarées par les navires de la période (taille = nombre de navires, variantes regroupées par le dictionnaire, destinations inconnues ou sans signification écartées) et, en petites bulles, leurs types de navires. Vue *Ports* — quand un navire change de destination, l'ancien port est relié au nouveau ; les flèches suivent le sens du trajet, leur épaisseur est le nombre de navires. Cet historique est enregistré depuis la 1.2.0 : la vue se remplit en quelques semaines. Un clic sur une bulle ou une flèche liste les navires ; le survol d'une destination montre aussi comment les équipages l'ont écrite (« écrit : NL RTM, ROTTERDAM »), et le dictionnaire des destinations lui donne un nom. Zoom avec les boutons + et −, un double-clic, Ctrl + molette ou en pinçant, puis glisser pour se déplacer ; les noms sont alors affichés en entier. « Voir en liste » donne la même information en texte.
- **Records** : réception la plus lointaine, plus grand navire, plus rapide (classes A et B, jusqu'à 50 nœuds pour les navires à grande vitesse et 40 pour les autres, pour écarter vitesses aberrantes et aéronefs), pavillon le plus rare, journée la plus chargée, plus longue présence continue, premier navire reçu, avec le navire et la date.
- **Signal et distance** : niveau moyen du signal des positions reçues, par tranches de 2 NM, sur la période ; choisissez une direction pour la comparer à toute la station. Une station saine montre une baisse régulière avec la distance ; une direction qui chute tôt signale un obstacle ou le diagramme de l'antenne. Le niveau vient du champ `signalpower` des messages d'AIS-catcher ; enregistré depuis la 1.2.0.
- **Alertes navires et résumés** (admin) : mêmes canaux que les alertes de réception, plus MQTT. Motifs activables un par un : liste de surveillance, détresse, militaire, autorités et secours, matières dangereuses, très grand navire, pavillon rare, grande plaisance, première visite, nouveau record de portée, propagation exceptionnelle (actifs par défaut une fois les alertes navires activées : surveillance, détresse, militaire, record de portée). Un navire n'alerte qu'une fois par passage et par motif ; plusieurs motifs font un seul message, avec type, pavillon (drapeau et code, 🇵🇦 PA ; depuis la 1.2.4), distance, direction, destination et, si l'adresse publique de la page est renseignée, un lien qui ouvre sa fiche. **Heures calmes** (la détresse passe quand même) et **maximum par heure** : les alertes retenues sont notées au journal, pas envoyées plus tard. **Résumés** quotidien (20 h par défaut) et/ou hebdomadaire (dimanche 20 h). **Canaux par type de message** : par exemple réception par e-mail, navires sur ntfy et MQTT, résumés sur Telegram. Les 100 derniers messages sont listés avec leur résultat.
- **Très grands navires et convois** : un pousseur ou un remorqueur déclare souvent la longueur de tout son convoi (un bateau de 15 m qui pousse des barges envoie 250 m). Depuis la 1.2.1, il n'a plus l'étiquette *très grand* et n'est plus pris pour le plus grand navire des records : types AIS 31, 32 et 52, codes fluviaux de convois poussés et de pousseurs, et tout navire vu avec le statut de navigation « remorquage » ou « poussage ». La règle a une option pour les compter quand même.
- **Navires connus** (admin) : le même chiffre que *depuis le début* sur la page. Un clic dessus détaille tous les émetteurs captés par catégorie : navires classe A et B, aéronefs de sauvetage, balises de détresse, et les stations de base et aides à la navigation (phares, bouées…) que la page ne compte pas, avec les aides par type (feux, marques cardinales et latérales… ; enregistré depuis la 1.2.1).
- **Navires militaires** : aucune série de MMSI n'est réservée aux navires de guerre. Chaque pays attribue les siens (le plus souvent dans sa plage normale), et beaucoup n'émettent pas, ou avec le type AIS 35. La règle repère le type 35 et les préfixes MMSI que vous indiquez dans l'admin.

## Home Assistant (MQTT)

Dans l'admin, **MQTT / Home Assistant** : serveur (par exemple le module Mosquitto de Home Assistant), port, identifiant et mot de passe, TLS facultatif (avec ou sans vérification du certificat, pour un certificat auto-signé sur le réseau local). « Envoyer un test » se connecte et publie un message de test.

Avec la découverte activée (par défaut), un appareil **AISSeaStats** apparaît dans Home Assistant avec ses capteurs : navires aujourd'hui, navires actifs, nouveaux navires du jour, messages du jour, messages de la dernière heure, portée du jour, record de portée, âge du dernier message, et un capteur de connectivité *Réception*. Le worker garde une connexion ouverte et publie chaque minute :

| Sujet | Contenu |
| --- | --- |
| `aisseastats/<station>/state` | JSON de toutes les valeurs, conservé (retain) |
| `aisseastats/<station>/availability` | `online` / `offline` ; le worker publie `offline` quand on l'arrête (`docker compose stop`, redémarrage, mise à jour), et le serveur le publie à sa place s'il plante ou si le Pi est coupé (last will) |
| `aisseastats/<station>/event` | alertes et résumés envoyés vers MQTT (QoS 1, non conservés) |
| `homeassistant/…/aisseastats_<id>/…/config` | découverte, conservée, rafraîchie toutes les heures |

Sans nouvelle valeur pendant 3 minutes (réglage « Indisponible après », de 60 à 3 600 s), Home Assistant affiche les capteurs « indisponible ». Le record de portée a des statistiques à long terme : sa courbe peut être gardée des mois. Seul le conteneur `worker` parle à MQTT : arrêter le conteneur `app` (page web et réception des données) ne change d'abord rien dans Home Assistant, puis *Réception* passe à « déconnecté » et *Dernier message* augmente, puisque plus aucune donnée AIS n'arrive.

![Tableau de bord Home Assistant construit avec les capteurs d'AISSeaStats : réception, dernier message, navires actifs, portée du jour, chiffres du jour, historique 24 h](screenshots/home-assistant.png)

*Tableau de bord Home Assistant réalisé par [@Phil353556](https://github.com/Phil353556).*

Aucun message n'est publié par navire. `<station>` est le nom de la station en minuscules (lettres, chiffres et tirets) ; les préfixes sont modifiables. Exemple d'automatisation : déclencheur `mqtt` sur `aisseastats/+/event`, condition `{{ trigger.payload_json.kind == 'vessel' }}`, puis une notification avec `{{ trigger.payload_json.title }}`.

**Vérifier ce qui est publié.** Avec les outils Mosquitto (paquet `mosquitto-clients`, ou dans un conteneur Mosquitto), avec l'identifiant et le mot de passe de votre serveur :

```sh
mosquitto_sub -h <serveur> -u <identifiant> -P '<mot de passe>' -t 'aisseastats/#' -v
docker exec mosquitto mosquitto_sub -h localhost -u <identifiant> -P '<mot de passe>' -t 'aisseastats/#' -v   # Mosquitto sous Docker
```

L'état arrive tout de suite (conservé), puis chaque minute ; « Envoyer un test » dans l'admin apparaît sur `…/event`. Le sujet reprend le nom de la station en minuscules (`SM35` → `aisseastats/sm35/…`).

**Pas encore de serveur MQTT ?** Avec Home Assistant : installez le module *Mosquitto broker* et créez un utilisateur Home Assistant pour AISSeaStats. Sinon, Mosquitto sous Docker, avec identifiant et mot de passe (Mosquitto 2 refuse les clients anonymes venant d'autres machines) :

```sh
mkdir -p ~/mosquitto/config
printf 'listener 1883\nallow_anonymous false\npassword_file /mosquitto/config/passwd\n' > ~/mosquitto/config/mosquitto.conf
docker run --rm -it -v ~/mosquitto/config:/mosquitto/config eclipse-mosquitto:2 \
  sh -c 'mosquitto_passwd -c /mosquitto/config/passwd aisseastats && chown mosquitto:mosquitto /mosquitto/config/passwd && chmod 0700 /mosquitto/config/passwd'
docker run -d --name mosquitto --restart unless-stopped -p 1883:1883 -v ~/mosquitto/config:/mosquitto/config eclipse-mosquitto:2
```

La deuxième commande demande le mot de passe de l'utilisateur `aisseastats` : choisissez-en un vrai, pas le nom de la station. Indiquez ensuite dans l'admin l'adresse du Pi, le port 1883, `aisseastats` et ce mot de passe.

## Exposer sur Internet

AISSeaStats est fait pour un réseau domestique. Pour rendre la page accessible de l'extérieur :

**Port public (1.3.0, recommandé)** : un second port ne sert que la page des statistiques, son API et les téléchargements publics ; l'admin, l'assistant d'installation et la réception des données y répondent « introuvable » (refusés par le serveur web, et vérifiés une seconde fois par PHP). Le port 8095 ne change pas : AIS-catcher, ShipFeeder et vos favoris continuent de l'utiliser. Pour l'activer, ajoutez à `.env`, puis lancez `docker compose up -d` (sans reconstruire l'image) :

```
COMPOSE_FILE=docker-compose.yml:docker-compose.public.yml
AISSEASTATS_PUBLIC_PORT=8096          # facultatif : un autre port si 8096 est pris
AISSEASTATS_PUBLIC_BIND=127.0.0.1     # facultatif : seulement depuis cette machine (reverse proxy sur le même Pi)
```

Faites ensuite pointer votre reverse proxy (ou votre box) vers **8096**, jamais vers 8095. Sans ces lignes, rien ne change et aucun port supplémentaire n'est réservé. Si le port est pris, `docker compose up` le dit (« port is already allocated ») : choisissez-en un autre.

**Sans le port public**, le reverse proxy doit lui-même tenir les pages privées à l'écart :

1. **Passez par un reverse proxy en HTTPS** (Caddy, Nginx Proxy Manager, Traefik, Cloudflare Tunnel…), jamais par le port 8095 directement. Exemple avec Caddy, qui obtient le certificat tout seul :

   ```
   ais.mondomaine.fr {
       @prive path /admin.php /setup.php /ingest.php
       respond @prive 404
       reverse_proxy 127.0.0.1:8095
   }
   ```

   Seules les statistiques sont publiées : l'admin, l'installation et l'ingestion restent accessibles depuis le réseau local à `http://<ip-du-pi>:8095`. Pour l'admin depuis l'extérieur, préférez un VPN (WireGuard, Tailscale) à une ouverture.
2. **N'écoutez que sur le Pi** quand le proxy tourne sur la même machine. Créez `docker-compose.override.yml` à côté de `docker-compose.yml` (Docker Compose 2.24 ou plus récent) :

   ```yaml
   services:
     app:
       ports: !override
         - "127.0.0.1:8095:8080"
   ```

   puis `docker compose up -d`. AIS-catcher sur le même Pi continue d'envoyer vers `http://127.0.0.1:8095/ingest.php` ; un AIS-catcher sur une autre machine doit alors passer par l'adresse du proxy. Git ne suit pas ce fichier : il survit aux mises à jour.
3. **Limitez le débit des requêtes** au niveau du proxy s'il le permet (`limit_req` de Nginx, module rate-limit de Caddy, règles Cloudflare), et **n'ouvrez que les ports 80/443** sur la box ou le pare-feu.
4. Renseignez **Admin → Station → adresse publique** pour que les alertes pointent vers la page publique, et pensez à **arrondir la position publiée**.
5. Les conteneurs sont durcis par défaut depuis la 1.2.2 (plus besoin de `docker-compose.hardened.yml`).

Derrière un proxy, l'adresse vue par `INGEST_ALLOW` et par la limite de connexions est celle du proxy : gardez l'ingestion sur le réseau local comme dans l'exemple.

## Bon à savoir

- **Sécurité (1.1.6)** : 10 mauvais mots de passe depuis une adresse (ou 100 au total) en 15 minutes bloquent la connexion admin pendant 15 minutes (`bin/reset-admin.php` lève le blocage) ; une session admin expire après 8 h d'inactivité ; la page publique ne pose aucun cookie aux visiteurs. Admin → Station permet d'arrondir à environ 1 km la position publiée sur la page et l'API, utile si l'antenne est à domicile et la page publique. Une entrée invalide dans `INGEST_ALLOW` est ignorée (et signalée dans les journaux) au lieu d'ouvrir l'ingestion à tous. Le conteneur worker tourne en `www-data`, sans privilège.
- **Sécurité (1.3.1)** : requêtes sortantes : recherche de photos, liste UN/LOCODE à votre demande, vos canaux d'alerte, l'interface web d'AIS-catcher si elle est renseignée et, une fois par jour, la liste des versions sur GitHub pour l'avis de nouvelle version (rien sur la station n'est envoyé ; désactivable dans Admin → Station). La langue choisie dans le menu est gardée dans le stockage local du navigateur et dans l'adresse, jamais dans un cookie.
- **Sécurité (1.2.0)** : chaque requête de l'API publique est arrêtée au bout de 20 secondes, pour que personne ne puisse occuper la base ; la construction de l'image échoue s'il manque une extension PHP ; un avertissement (non bloquant) s'affiche pour un mot de passe admin de moins de 8 caractères ; MQTT vérifie le certificat TLS du serveur sauf si vous le désactivez ; mots de passe et jetons ne sont jamais réaffichés dans l'admin. Depuis la 1.2.2, `docker-compose.yml` retire lui-même au conteneur web les privilèges dont ses serveurs n'ont pas besoin et empêche tout conteneur d'en regagner (`no-new-privileges`) ; `docker-compose.hardened.yml` est gardé pour que les anciennes commandes fonctionnent encore.

- **Zones nommées** (page admin) : par défaut une route va d'un secteur à un autre (`Sud-Ouest → Nord-Est` ; `Ouest → Ouest` pour les navires arrivés et repartis du même côté, souvent à quai ou au mouillage). Ajoutez une écluse, un port ou une ville pour lire `Port → Écluse nord`.
- **Noms des ports (UN/LOCODE, 1.2.0)** : beaucoup d'équipages tapent le code UN/LOCODE du port (`NLRTM`, `FRSML`, `IEORK`). Dans la carte du dictionnaire, « Compléter avec les noms UN/LOCODE » télécharge depuis votre station la liste de l'UNECE (environ 7 Mo, extrait [datasets/un-locode](https://github.com/datasets/un-locode) ; environ 17 500 ports gardés) et affiche `NLRTM` comme *Rotterdam* partout : carte des routes, constellation, listes et fiches des navires. La liste n'est pas livrée avec AISSeaStats, car sa licence ne permet pas clairement de la redistribuer : elle n'est téléchargée qu'à votre demande. Les noms saisis dans le dictionnaire restent prioritaires ; « Mettre à jour la liste » et « Retirer la liste » font ce qu'ils disent.
- **Dictionnaire des destinations** (page admin) : les équipages saisissent la destination librement (`FRSML`, `FR SML`, `SAINT-MALO`, `ST-MALO`…). Regroupez les variantes d'un port sous un seul nom, par exemple `SAINT-MALO, ST-MALO, FR SML` → `FRSML`. Les valeurs sans signification (`0`, `Q`…, et depuis la 1.2.0 `FOR ORDERS`, « en attente d'ordres ») s'affichent « Inconnue ».
- **Portée maximale plausible** (1 500 NM par défaut) : la propagation troposphérique peut amener des messages de plus de 1 000 NM. Au-delà de 50 NM, une position ne compte pour les records de portée que si le navire a été reçu peu avant à une position cohérente.
- **Graphique des navires** : cliquez sur une barre pour voir la liste des navires de cette heure, ce jour ou ce mois.
- **Photos** : dans l'ordre, votre propre photo (admin → Photos de navires, ou lien « Ajouter une photo » sur la fiche quand vous êtes connecté), puis une photo libre de Wikimedia Commons ou Wikidata (par IMO ou MMSI). Beaucoup de bateaux de pêche et de plaisance n'ont aucune photo libre : ajoutez la vôtre. VesselFinder, ShipSpotting et aiscatcher.org sont proposés en liens : leurs conditions n'autorisent pas la récupération automatique de leurs photos.
- **Alertes** (page admin) : AIS-catcher ne prévient pas quand la réception s'arrête ; AISSeaStats envoie un message après N minutes sans rien recevoir (30 par défaut), puis un autre quand la réception revient. Canaux, au choix et cumulables : **ntfy** (application sur téléphone, serveur public ntfy.sh ou le vôtre, avec un nom de sujet difficile à deviner), **Telegram** (bot créé avec @BotFather), **webhook** (JSON lisible par Discord, Slack, Gotify, Home Assistant…) et **e-mail** (serveur SMTP de votre messagerie). Le bouton « Envoyer un test » vérifie chaque canal. Ces alertes partent du Pi : s'il est éteint ou sans réseau, seule une URL **heartbeat** (healthchecks.io, Uptime Kuma en mode Push…) permet d'être prévenu.
- **Lire les statistiques (1.1.0)** : chaque navire compte une fois par heure, jour ou mois, dans la tranche de sa position la plus lointaine (moins de 20 NM, 20 à 50 NM, au-delà, ou distance inconnue). Un jour est signalé en **propagation exceptionnelle** (triangle orange) quand sa portée vaut au moins deux fois la portée habituelle (médiane des 30 jours précédents), avec 20 NM de plus et au moins 3 navires entendus au-delà de 1,5 fois cette portée ; prévisions sur [dxinfocentre.com](https://dxinfocentre.com/tropo_eur.html). Les **habitués** sont classés selon la régularité du temps entre deux passages (de la fin de l'un au début du suivant, 4 passages au moins). Les **heures d'affluence** ne comptent que les heures avec des messages. Dans la **réception de la station**, une case rouge signifie « aucun message » : panne, ou simplement pas de trafic sur une zone calme.
- **Top routes (1.1.5)** : une route est le couple « zone où le navire a été entendu pour la première fois → zone où il l'a été pour la dernière fois » (secteurs autour de la station, ou vos zones nommées). Sur la carte, chaque route suit son trajet réel le plus typique : parmi ses 12 derniers passages qui ont encore des positions (gardées 30 jours par défaut), celui qui ressemble le plus aux autres. Sur un fleuve, elle suit les méandres ; un détour ou une position aberrante n'est pas choisi. Sans positions pour la période, la route reste une ligne droite entre les points d'entrée et de sortie moyens.
- **Densité du trafic (1.1.3)** : chaque heure, un navire vu dans une zone d'environ 1 km y compte une fois (navire-heures) : un rail emprunté par beaucoup de navires ressort, un navire à quai toute la journée compte une fois par heure. Stations de base et aides à la navigation ne comptent pas. Le worker ajoute chaque heure environ 5 minutes après sa fin et garde 400 jours : la carte couvre aussi les longues périodes. À l'installation de la 1.1.3, elle démarre avec les positions encore conservées (30 jours par défaut), en 3 minutes environ. La portée de la période (trait plein) et le record absolu de portée (pointillés) sont tracés par secteur de 10° sur la heatmap, comme le graphique de portée ; la case en haut à droite de la carte masque l'un ou l'autre.
- **Liste d'une barre et records (1.1.1)** : un clic sur une barre liste ses navires avec un carré de la couleur de leur tranche et leur distance maximale ; les totaux par tranche, en haut, comptent toute la barre même si la liste s'arrête à 300 navires. Tri par messages (par nom pour une heure) ou par distance ; un clic sur une tranche ne liste que ses navires, un second clic les montre tous. Au survol du graphique de portée, chaque secteur de 10° indique le navire du record, sa date et son heure. Les records antérieurs à la 1.1.1 retrouvent leur heure grâce aux positions encore conservées (30 jours) ; les plus anciens n'affichent que leur jour.
- **Navire sans nom** : le nom n'arrive que dans le message d'identité (AIS type 5, ou 24 en classe B), envoyé toutes les 6 minutes et plus long qu'une position, donc le premier perdu en limite de portée. Dans l'admin, **Débogage : messages reçus** enregistre ce qu'AIS-catcher envoie pour ce MMSI et montre quels types de messages arrivent.
- **Taille de la base** : l'admin affiche la taille des statistiques (quelques Mo). Le dossier de MariaDB dépasse 100 Mo dès l'installation, car il contient des fichiers de taille fixe, surtout le journal de transactions de 96 Mo. C'est normal, seules les données grandissent.
- **Carte « Access blocked »** ou **graphique vide après changement de période** : corrigés en 1.0.0-beta.4, mettez à jour puis rechargez la page.
