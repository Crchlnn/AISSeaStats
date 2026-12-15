# Journal des modifications

Version anglaise : [CHANGELOG.md](../CHANGELOG.md).

## 1.3.4 — 15/12/2026

Nouveautés
- Admin → Données → *Analyser les données* : une fenêtre en lecture seule qui liste les pointes de portée (un record très au-dessus de la portée habituelle de sa direction et des 3 directions de chaque côté), les positions trop lointaines (au-delà d'une limite proposée d'après les données, modifiable), les MMSI fantômes (entendus au plus deux fois sur un seul jour, il y a plus d'un jour ; navires nommés gardés sauf s'ils sont inclus) et les navires qui sautent (le plus de positions écartées sur 30 jours). L'admin coche ce qu'il faut supprimer et confirme ; la suppression se fait en une transaction, et les navires et la distance maximale de chaque heure et jour touchés sont recalculés
- Admin → Station : l'environnement de la station (côte ou mer ; rivière, canal ou lac ; automatique, deviné d'après les bateaux fluviaux et les distances habituelles), qui règle les seuils ; en côte, les jours de propagation exceptionnelle ne sont pas touchés
- MMSI exclus (issue #13, demandé par @andlil) : refusés dès l'arrivée, comptés comme « exclus » dans les messages écartés ; à l'ajout, ses données enregistrées peuvent aussi être supprimées
- Les positions écartées (vitesse impossible, au-delà de la portée maximale) sont comptées par navire et par jour, gardées 90 jours
- Plusieurs sites qui alimentent un même AISSeaStats sont détectés grâce à la position envoyée par AIS-catcher ; les contrôles de distance de l'analyse sont alors désactivés. Une station mobile n'a droit qu'aux contrôles par MMSI

Modifications
- La suppression d'un navire (Admin → Données) recalcule désormais les navires de toutes les heures où il a été vu (avant : seulement celles avec une distance), et les nouveaux navires de son premier jour
- Espagnol : corrections de Victor R. (PR #12, via @kx1t), merci ! La moyenne sur 7 jours revient dans l'aide du graphique des navires, et « del período » dans l'export

Base de données : migration 016 (tables mmsi_ban et reject_daily), appliquée au démarrage.

## 1.3.3 — 11/12/2026

Nouveautés
- Graphique Navires vus : une courbe de tendance, la moyenne sur 7 jours des navires vus par jour, sur 7, 30 et 90 jours (issue #11). Une fenêtre de 7 jours lisse le rythme de la semaine. Aujourd'hui (pas fini) et les jours sans aucun message (récepteur coupé) n'y entrent pas : la ligne s'interrompt pendant une panne au lieu de plonger ; elle commence dès que 4 des 7 derniers jours ont été reçus, en tenant compte des 6 jours avant la période. Masquable d'un clic sur sa légende ; sa valeur est dans la bulle d'une barre. Pas de ligne sur les graphiques par heure (48 h) et par mois (1 an, Tout)

Base de données : aucun changement.

## 1.3.2 — 09/12/2026

Nouveautés
- Carte Top routes, admin seulement : *Sélectionner une zone* trace un rectangle (4° sur 4° au plus, à la souris ou d'un doigt) et affiche ses coordonnées ouest, sud, est et nord, avec un bouton qui les copie sous la forme `ouest,sud,est,nord` pour la carte communautaire d'AIS-catcher. Contribution de @Phil353556 (PR #10), merci !
- Traductions néerlandaise et espagnole améliorées par @kx1t (PR #9), merci !

Modifications de la PR #10 avant publication
- L'outil n'apparaît que pour l'admin connecté ; son aide ne s'affiche que pendant le tracé, la carte ne change pas pour les visiteurs

Correction
- Tests : le test des langues ne dépend plus de la langue enregistrée dans la base de test

Base de données : aucun changement.

## 1.3.1 — 03/12/2026

Sept langues, composition de la flotte, pages de passages plus grandes, avis de nouvelle version, et les corrections demandées par les testeurs.

Nouveautés
- Sept langues : catalan, anglais (GB et US), espagnol, français, néerlandais et portugais du Brésil, avec un menu à drapeau en haut de chaque page pour en choisir une. Contribution de @kx1t (PR #7), merci ! Le choix du visiteur est gardé dans le navigateur (stockage local) et dans l'adresse (`?lang=`), jamais dans un cookie
- Composition de la flotte : deux anneaux sous le graphique des navires, pavillons (les 8 plus vus, autres, inconnu) et types des navires vus sur la période ; une part liste ses navires
- Explorateur de passages : 50, 100, 500, 1 000 ou 2 000 lignes par page, mémorisé ; dans toutes les listes à pages, le numéro de la première ligne affichée peut être saisi pour y aller
- Avis de nouvelle version : une fois par jour, le worker lit les étiquettes de version sur GitHub (anonyme, rien n'est envoyé) ; la carte d'état de l'admin et, pour l'admin connecté seulement, le bas de la page des statistiques signalent une version plus récente. Désactivable dans Admin → Station
- Admin → Données : les cases de densité très au-delà de la meilleure portée de la station (positions fausses gardées avant la 1.2.2) sont comptées et peuvent être supprimées
- Admin → Récepteur : la raison pour laquelle AIS-catcher n'a pas pu être lu, dans la langue de l'admin (clé absente ou fausse, port du panneau de contrôle, API désactivée ou AIS-catcher trop ancien, adresse injoignable, autre service), et un pas à pas avec captures dans le README
- Santé de la station : « Aucun message dans la dernière minute » au lieu de tirets quand AIS-catcher n'a rien reçu pendant la dernière minute

Corrections
- Carte de densité : plus dézoomée sur toute une mer par quelques cases lointaines erronées ; cadrée sur les cases dans la meilleure portée de la station (toutes les cases pour une station mobile)
- Admin : après un enregistrement, la page revient sur la carte enregistrée, avec son message dans la carte, au lieu du haut de la page
- Issues de la PR #7, avant publication : les pages admin et d'installation gardent leurs en-têtes de sécurité (Content-Security-Policy) ; la constellation s'affiche de nouveau ; silhouette de navire et carte des passages rétablies ; 25 tests rétablis ; les codes de langue enregistrés avant la 1.3.1 (`fr`, `en`, dans les réglages et ceux des alertes) sont lus comme `fr-FR` et `en-GB`, pour que les stations gardent leur langue
- Les messages des formulaires de l'admin et de l'installation suivent la langue choisie dans le menu
- Documentation : `/api/v1/health` d'AIS-catcher demande la v0.71 compilée le 27 novembre 2026 ou après (la 1.3.0 disait « 0.71 ou plus récent »)

Base de données : aucun changement.

## 1.3.0 — 02/12/2026

Trois onglets, un explorateur de passages, la santé de la station, un port public, une langue par fichier, les stations mobiles.

Nouveautés
- La page des statistiques a trois onglets, qui suivent tous la période choisie en haut : Statistiques, Passages, Santé de la station ; un lien en ouvre un directement (`#passages`, `#health`)
- Statistiques : chaque carte se replie avec la flèche devant son titre, mémorisé dans le navigateur ; « Afficher toutes les cartes » les fait revenir
- Explorateur de passages : les passages de la période, filtrés par type, pavillon, zone (entrée ou sortie) et durée minimale, du plus récent, du plus long ou du plus lointain, avec le détail de chaque passage et sa trace sur une carte
- Santé de la station : messages par heure et par canal (A et B) avec le niveau de signal moyen ; réception de la station (déplacée depuis le bas de la page) ; et, quand l'admin indique l'adresse web d'AIS-catcher (Admin → Récepteur), ce qu'AIS-catcher dit de son récepteur chaque minute par son API web (`GET /api/v1/health`, AIS-catcher 0.71 ou plus récent) : état et contrôles, messages par minute, équilibre des canaux, bruit de fond et écart à la médiane de la semaine, écrêtage, décalage de fréquence, récepteurs, GPS. Bruit de fond et écrêtage sont tracés heure par heure et gardés 90 jours, pour comparer avant et après un changement de gain ou d'antenne
- La version d'AIS-catcher, son décodeur et le matériel, envoyés avec chaque lot, sont conservés : version et décodeur dans l'onglet santé, le matériel (numéro de série, réglages) dans l'admin seulement
- Home Assistant : cinq capteurs de plus quand l'adresse web d'AIS-catcher est renseignée : état du récepteur, bruit de fond, écrêtage, décalage de fréquence, messages par minute
- Port public facultatif (8096 par défaut) qui ne sert que la page des statistiques, son API et les téléchargements publics : l'admin, l'assistant d'installation, la réception des données et les exports admin y sont refusés par le serveur web puis par PHP. S'active depuis `.env` (`COMPOSE_FILE=docker-compose.yml:docker-compose.public.yml`), sans reconstruire l'image ; le port 8095 ne change pas. Demandé par @kx1t
- Langues : un fichier par langue (`lang/<code>.json`, avec son nom, sa locale et son séparateur décimal) ; les menus, le choix selon le navigateur (variantes régionales comprises, comme pt-BR), les nombres et les dates suivent les fichiers présents, les textes manquants s'affichent en anglais. `php bin/lang-check.php` liste ce qui manque à une traduction ; guide pour les traducteurs : docs/TRANSLATING.md
- Station mobile (bateau, véhicule), Admin → Station : la position envoyée par AIS-catcher avec chaque lot déplace la station ; distances, portée et directions sont mesurées depuis sa position du moment
- Les messages refusés par un canal ou restés sans réponse (alertes, alertes navires, résumés) sont renvoyés après 1, 5, 15 et 60 minutes, puis abandonnés ; ceux en attente sont listés dans l'admin
- Documentation : installation avec ShipFeeder (sortie AISSeaStats native, par @kx1t), port public, onglet santé, traduction

Corrections
- Journal des modifications et README de la 1.2.4 : le crédit de la PR #6 ne parle plus de « première contribution extérieure » (@Phil353556 avait contribué avant)
- Les chiffres de l'admin (mégaoctets, nombres) utilisent le séparateur décimal de la langue

Base de données : migration 015 (santé du récepteur par minute, trace d'une station mobile, messages en attente de renvoi), appliquée automatiquement.

## 1.2.4 — 01/12/2026

Nouveautés
- Alertes navires : le drapeau en emoji à côté du code pays (« 🇵🇦 PA »), sur tous les canaux (ntfy, Telegram, webhook et Discord, e-mail, MQTT). Contribution de @dziban303 (PR #6), merci ! Là où les drapeaux ne sont pas dessinés (Windows), les deux lettres s'affichent à la place
- Résumés quotidiens et hebdomadaires : le navire du record de portée et les navires remarquables sont précédés de leur drapeau. Les résumés webhook et MQTT contiennent aussi `range_country`

## 1.2.3 — 26/11/2026

Correction
- `docker-compose.hardened.yml` : depuis la 1.2.2 ses options sont déjà dans `docker-compose.yml`, et les répéter faisait refuser par Docker Compose la commande `docker compose -f docker-compose.yml -f docker-compose.hardened.yml …` (« security_opt items at 0 and 1 are equal »). Le fichier est maintenant vide et gardé seulement pour que cette commande fonctionne encore. Les installations qui utilisent simplement `docker compose up -d` n'étaient pas concernées

## 1.2.2 — 26/11/2026

Des données fiables : corrections issues de la revue de code du 20/11/2026, téléchargements, et durcissement par défaut.

Corrections
- Ingestion : chaque message est vérifié seul. Un message sans MMSI valide, vieux de plus de 400 jours ou avec un champ mal formé est écarté, le reste du lot est gardé (une valeur imbriquée là où un nombre est attendu pouvait faire échouer tout le lot). Les raisons (MMSI invalide, trop ancien, mal formé, au-delà de la portée maximale, vitesse impossible) sont comptées par lot, renvoyées à l'expéditeur et affichées pour la dernière heure dans la carte d'état de l'admin
- Messages en retard : un message d'identité plus ancien que le dernier reçu pour le navire (lot en retard, second récepteur) ne fait que compléter ce qui manque, il ne remplace plus un nom, une destination, une taille ou un type plus récents, et n'enregistre plus de faux changement de destination
- Passages : la position de sortie ne recule plus dans le temps quand une position en retard arrive dans un lot suivant (son heure est maintenant enregistrée)
- Supprimer un navire : efface aussi ses records de portée (une position lointaine aberrante restait en record), ses changements de destination, ses alertes et ses messages capturés, et recalcule sans lui les nombres de navires et distances maximales par heure et par jour. « Aucune donnée pour ce MMSI » quand il n'y a rien à supprimer
- Effacer les données (admin et `bin/reset-data.php`) : vide aussi la densité du trafic, les niveaux de signal, l'historique des destinations, les alertes envoyées et les messages capturés, et repart de zéro pour la densité. Réglages, zones, règles d'alerte et photos sont conservés
- Signal et distance : la dernière tranche, qui regroupe tout ce qui est reçu à partir de 300 NM, indique « ≥ 300 NM » au lieu de « 300–302 NM »
- Records : la date du plus rapide est celle où il a atteint cette vitesse (enregistrée désormais), le plus grand navire indique sa dernière réception
- Constellation, vue Ports : un clic sur un port liste les navires dont l'historique de destinations le contient, autant que la bulle en compte (seuls ceux qui s'y rendaient encore étaient listés)
- Page des statistiques : une réponse arrivée en retard (réseau lent, changement rapide de page, de tri ou de recherche) ne remplace plus une plus récente ; une fiche de navire n'affiche plus le navire ouvert juste avant
- Capture de débogage : pendant une capture, la table est ramenée à sa taille chaque minute au lieu de chaque heure
- MQTT : après un changement de nom de la station ou de préfixe, « offline » part sur les anciens sujets, puis les anciens messages conservés sont effacés, ainsi que les anciennes configurations de découverte Home Assistant quand le préfixe de découverte change ou que la découverte est désactivée : plus d'entités en double ou mortes
- Photos ajoutées dans l'admin : 500 au plus, 200 Mo au total

Nouveautés
- Téléchargements en bas de la page des statistiques, pour la période choisie : navires (CSV ou JSON), statistiques par jour (CSV ou JSON), portée de réception de la période et depuis le début (GeoJSON). Admin → Exports : passages (CSV ou JSON) et traces des navires (GeoJSON). Les CSV s'ouvrent dans les tableurs (UTF-8 avec BOM) et sont protégés contre l'injection de formules
- Docker : `docker-compose.yml` est lui-même durci (conteneur web limité à SETUID, SETGID et KILL ; `no-new-privileges` pour tous les conteneurs), comme validé par la CI depuis la 1.2.0 ; `docker-compose.hardened.yml` n'est gardé que pour les anciennes commandes
- Docker : `MARIADB_AUTO_UPGRADE` est activé : après une image MariaDB plus récente, ses tables système sont mises à jour au démarrage (après sauvegarde)

Base de données : migration 014 (heure de sortie des passages, raisons des rejets dans le journal d'ingestion, date de la vitesse maximale), appliquée automatiquement.

## 1.2.1 — 13/11/2026

Améliorations issues des retours des utilisateurs (Discord, GitHub, utilisateurs de Home Assistant).

Corrections
- Étiquette « très grand » : les pousseurs et remorqueurs déclarent la longueur de tout leur convoi (un bateau de 15 m qui pousse des barges envoie 250 m, exemple ANGIE GOLDING, MMSI 366994190). Ils n'ont plus l'étiquette « très grand » et ne sont plus pris pour le plus grand navire des records : types AIS 31, 32 et 52, codes ERI fluviaux de convois poussés et de pousseurs, et navires vus avec le statut de navigation 11 ou 12 (remorquage, poussage). Option dans les règles pour les compter quand même. Les étiquettes sont recalculées au démarrage du worker
- Admin, navires connus : même chiffre que « depuis le début » sur la page (les stations de base et aides à la navigation n'étaient comptées que dans l'admin, d'où 3 713 contre 3 596 sur une station)

Nouveautés
- Admin : un clic sur « Navires connus » détaille tous les émetteurs par catégorie (classe A, classe B, aéronefs SAR, balises de détresse, stations de base, aides à la navigation, classe pas encore connue), le total de la page et le total complet, les aides à la navigation par type (feux, marques cardinales, latérales, danger isolé, eaux saines, marques spéciales…) et la liste de chaque catégorie avec distance et dernier message
- Home Assistant : le worker publie « offline » et se déconnecte quand on l'arrête (docker stop, redémarrage, mise à jour), sans attendre le « last will » du serveur ; l'image contient pour cela l'extension PHP pcntl (vérifiée à la construction)
- Home Assistant : réglage « Indisponible après » (60 à 3 600 s, 3 minutes par défaut au lieu de 10) ; le record de portée a `state_class: measurement` (statistiques à long terme). Merci aux utilisateurs de Home Assistant qui ont testé les deux
- Documentation : exemple de tableau de bord Home Assistant par @Phil353556 ; effet de l'arrêt du conteneur `app` ou `worker` dans Home Assistant

Base de données : migration 013 (marque de remorquage et type d'aide à la navigation), appliquée automatiquement.

## 1.2.0 — 27/10/2026

Tout le contenu de la 1.2.0-beta.1 (MQTT et Home Assistant, alertes navires et résumés, constellation, records, signal et distance, durcissement ; voir plus bas), plus les retours des testeurs :

Nouveautés
- Navires remarquables : les étiquettes au-dessus de la liste sont des filtres ; un clic sur « Militaire » ne liste que les navires militaires, un second clic les montre tous. Le filtre est appliqué dans la base, pour qu'une étiquette rare ne se perde pas au-delà des 30 derniers passages (ticket #4)
- Constellation : zoom avec les boutons + / − / ⟲, un double-clic, Ctrl + molette ou en pinçant, puis glisser pour se déplacer ; une fois zoomé, les noms sont affichés en entier et gardent leur taille à l'écran. Le survol d'une destination montre comment les équipages l'ont écrite (« écrit : NL RTM, ROTTERDAM »)
- Noms des ports (admin → dictionnaire des destinations) : « Compléter avec les noms UN/LOCODE » télécharge à la demande, depuis la station, la liste de l'UNECE (environ 17 500 ports) et affiche `NLRTM` comme *Rotterdam* dans la carte des routes, la constellation, les listes et fiches des navires. La liste n'est pas livrée avec AISSeaStats (licence floue) ; les noms saisis dans le dictionnaire restent prioritaires
- Documentation : capture de la vue Ports ; vérification de MQTT avec `mosquitto_sub` et installation de Mosquitto avec identifiant et mot de passe

Corrections
- Admin, thème sombre choisi avec le bouton de la page : les boutons secondaires (Déconnexion, Statistiques, nouveau jeton…) avaient un texte noir sur fond sombre
- Constellation sur téléphone : les noms qui dépassaient du dessin sont raccourcis et dessinés au-dessus des bulles
- Signal et distance : plus de grande zone vide tant qu'il n'y a pas de données
- Top routes : secteurs écrits en entier (« Ouest → Ouest ») ; le « O » d'Ouest ressemblait à un zéro
- Admin sur téléphone : la liste des fichiers de débogage n'élargit plus la page au-delà de l'écran
- Les destinations « FOR ORDERS » / « FOR ORDER » (en attente d'ordres) ne sont plus prises pour un port
- Records, plus rapide : jusqu'à 50 nœuds pour les navires à grande vitesse et 40 pour les autres, pour écarter une vitesse aberrante (55 nœuds pour un ferry)
- Mot de passe perdu : la page de connexion et le README indiquent de lancer `docker compose exec app …` depuis le dossier d'installation, ou `docker exec -it aisseastats-app-1 …` depuis n'importe où (ticket #5)
- CI et publication : actions GitHub passées à leurs versions Node 24 (setup-qemu v4, setup-buildx v4, login v4, metadata v6, build-push v7)

Base de données : migration 012 (noms des ports UN/LOCODE, vide tant que l'admin n'a pas téléchargé la liste), appliquée automatiquement. Depuis la 1.1.6, les migrations 009 à 012 sont appliquées.

## 1.2.0-beta.1 — 23/10/2026

Version de test : publiée seulement sous l'étiquette d'image `1.2.0-beta.1` (jamais `latest`). La 1.2.0 définitive suit dans une à deux semaines.

Nouveautés
- Home Assistant par MQTT (admin → MQTT / Home Assistant) : le worker garde une connexion au serveur MQTT et publie chaque minute, en conservé, l'état de la station sur `aisseastats/<station>/state` (navires du jour, navires actifs, nouveaux navires du jour, messages du jour et de la dernière heure, portée du jour, record de portée, âge du dernier message, réception oui/non). Avec la découverte, un appareil « AISSeaStats » et ses 9 capteurs apparaissent seuls dans Home Assistant. `availability` vaut `online`, et le serveur publie lui-même `offline` si le worker s'arrête (last will). Identifiant et mot de passe, TLS avec ou sans vérification du certificat, bouton de test. Pas de message par navire
- Alertes navires (admin → Alertes navires et résumés) : liste de surveillance, détresse, militaire, autorités et secours, matières dangereuses, très grand navire, pavillon rare, grande plaisance, première visite, nouveau record de portée, propagation exceptionnelle ; actifs par défaut une fois activées : surveillance, détresse, militaire, record de portée. Une fois par navire, motif et passage ; plusieurs motifs en un seul message avec type, pavillon, distance, direction, destination et lien vers la fiche. Heures calmes (sauf détresse) et maximum par heure ; les 100 derniers messages sont listés avec leur résultat
- Résumés quotidien et/ou hebdomadaire à l'heure choisie : navires, nouveaux navires, messages, meilleure portée, navires remarquables, heure la plus chargée ; un bouton envoie tout de suite le résumé du jour
- Canaux par type de message (réception, navires, résumés) parmi ntfy, Telegram, webhook, e-mail et MQTT. Les alertes de réception partent toujours vers tous les canaux configurés, MQTT compris s'il est activé ; « Envoyer un test » des alertes teste aussi MQTT. Les messages webhook et MQTT portent `kind` et, pour un navire, `mmsi`, `triggers`, `distance_nm` et `url`
- Admin → Station : adresse publique facultative de la page, pour les liens des alertes et résumés et le lien « Visiter » de Home Assistant ; `?mmsi=<numéro>` ouvre la fiche d'un navire sur la page
- Constellation : destinations déclarées par les navires de la période autour de la station, avec leurs types (bulles en relief), ou réseau des ports reliés par les changements de destination des navires, flèches dans le sens du trajet ; top 10, 20 ou 30 ; clic sur une bulle ou une flèche pour lister ses navires ; même information en liste
- Records : réception la plus lointaine, plus grand navire, plus rapide, pavillon le plus rare, journée la plus chargée, plus longue présence continue, premier navire reçu
- Signal et distance : niveau moyen du signal par tranches de 2 NM sur la période, pour toute la station et par direction
- Règles de l'admin : explication qu'aucune série de MMSI n'est réservée aux navires militaires

Durcissement (seconde revue de sécurité, 22/10/2026)
- API publique : chaque requête est arrêtée au bout de 20 secondes (`max_statement_time` de MariaDB)
- La construction de l'image échoue s'il manque une extension PHP nécessaire (mbstring, pdo_mysql, json, zlib, OPcache)
- README : « Exposer sur Internet » (reverse proxy HTTPS, admin et ingestion gardés sur le réseau local, écoute sur 127.0.0.1 avec `docker-compose.override.yml`, limitation du débit, pare-feu)
- CI : la vraie pile Docker (base, web, worker) est démarrée et testée de bout en bout (installation avec le code à usage unique, ingestion gzip, connexion admin, worker, données conservées après redémarrage, processus en `www-data`) ; tests MQTT contre Mosquitto
- `docker-compose.hardened.yml` (facultatif) : conteneur web sans privilèges Linux hormis ceux dont ses serveurs ont besoin, `no-new-privileges` ; en cours de validation par la CI, donc pas utilisé par défaut
- Avertissement non bloquant pour un mot de passe admin de moins de 8 caractères (à l'installation et au changement)
- Publication : l'étiquette majeure (`1`) est aussi publiée, `AISSEASTATS_VERSION=1` suit donc toutes les versions 1.x

Base de données : migrations 009 (journal des alertes), 010 (historique des destinations déclarées), 011 (niveau de signal par distance), appliquées automatiquement. L'historique des destinations et les niveaux de signal démarrent avec cette version.

## 1.1.6 — 21/10/2026

Sécurité (revue de code du 21/10/2026 ; aucun constat critique ni haut)
- Connexion admin : les échecs sont comptés par adresse et au total ; après 10 échecs depuis une adresse, ou 100 en tout, en 15 minutes, la connexion est refusée pendant 15 minutes, même avec le bon mot de passe. La pause de 2 secondes après un échec disparaît : elle occupait un processus PHP, si bien que quelques échecs par seconde pouvaient figer le site. `bin/reset-admin.php` lève aussi le blocage
- Assistant d'installation : demande un code à usage unique affiché à la fin d'`install.sh`, dans les journaux du conteneur et par `bin/setup-code.php`, pour que seule la personne qui gère le serveur devienne administrateur ; deux formulaires envoyés en même temps ne peuvent plus terminer tous les deux l'installation
- Photos de navires : cherchées en ligne seulement pour les navires reçus par la station, 30 recherches par minute au plus ; les anciennes recherches sont purgées
- Ingestion : les envois avec un jeton faux ou absent ne sont plus journalisés comme des lots (n'importe qui pouvait remplir le journal ou fausser les indicateurs) ; l'admin affiche toujours le dernier refus, pour repérer un mauvais jeton dans AIS-catcher. Le résumé public ne contient plus le dernier lot
- `INGEST_ALLOW` : une entrée au préfixe absent ou invalide (`192.168.1.0/`, `/abc`, `/40`) est ignorée et signalée dans les journaux ; elle autorisait toutes les adresses
- Conteneur worker : tourne en `www-data`, sans capacités Linux et avec `no-new-privileges`
- Admin → Station : option pour arrondir à environ 1 km la position publiée sur la page et l'API ; les distances utilisent toujours la position exacte
- Les sessions admin expirent après 8 h d'inactivité ; la page publique n'ouvre plus de session pour chaque visiteur
- Noms de zones échappés sur la carte de l'admin ; `SECURITY.md` et le libellé du réglage des photos mis à jour (la recherche de photos n'est plus le seul appel sortant)

Base de données : migration 008 (échecs de connexion admin), appliquée automatiquement.

## 1.1.5 — 15/10/2026

Améliorations
- Carte des top routes : chaque route est tracée le long de son trajet réel le plus typique, celui de ses 12 derniers passages qui ressemble le plus aux autres, au lieu d'une ligne droite entre l'entrée moyenne et la sortie moyenne. Sur un fleuve ou un chenal sinueux, la route suit l'eau ; un détour ou une position aberrante n'est pas choisi. Sans positions pour la période (gardées 30 jours par défaut), la ligne droite est conservée
- Flèches des routes dimensionnées en pixels (identiques à tous les zooms) et détourées : les routes courtes d'un fleuve ou d'un port ne sont plus recouvertes par de grands triangles ; la flèche d'une route suit sa mise en évidence depuis la liste
- Mot de passe d'administration : plus de longueur minimale (il ne doit simplement pas être vide), à l'installation comme au changement, à la demande de plusieurs utilisateurs ; deux mots de passe différents ont désormais leur propre message

Pas de migration de base de données.

## 1.1.4 — 13/10/2026

Améliorations
- Carte de densité du trafic : la portée de la période (trait plein) et le record absolu de portée (pointillés) sont tracés par secteur de 10° autour de la station, comme le graphique de portée ; la case des calques en haut à droite de la carte affiche ou masque chacun (repliée en icône sur téléphone). Sans données de densité, la carte se cadre sur la portée
- Après une mise à jour, le worker construit l'historique de densité par 240 heures par minute au lieu de 48 : 3 minutes environ pour 30 jours de positions au lieu de 15. En attendant, la carte indique jusqu'à quand l'historique est traité, au lieu de « Pas encore de données »

Pas de migration de base de données.

## 1.1.3 — 13/10/2026

Corrections
- Un lot d'AIS-catcher pouvait être perdu avec « Record has changed since last read in table 'stats_hourly' » (MariaDB 11.8, celle de l'image `mariadb:11`, refuse par défaut une transaction qui écrit une ligne modifiée entre-temps par le worker) (ticket #2). Les sessions de base de données passent en READ COMMITTED, et un lot arrêté par un tel conflit, un interblocage ou une attente de verrou trop longue est rejoué depuis le début (jusqu'à 4 fois), compté une seule fois
- Deux lots arrivant en même temps (deux récepteurs) n'écrasent plus mutuellement les compteurs des navires : les navires et passages mis à jour sont verrouillés jusqu'à l'enregistrement du lot

Nouveautés
- Densité du trafic : heatmap des trajets sous la carte des routes (ticket #3, suggestion de @Phil353556). Navire-heures par zone d'environ 1 km, calculés par le worker chaque heure et gardés 400 jours, pour toutes les périodes de la page ; stations de base et aides à la navigation exclues. Après la mise à jour, le worker la remplit en quelques minutes avec les positions encore conservées (30 jours par défaut)
- Leaflet.heat 0.2.0 (licence BSD-2) inclus pour dessiner la heatmap

Base de données : migration 007 (table `traffic_cell`), appliquée automatiquement.

## 1.1.2 — 10/10/2026

Installation et mises à jour
- Image toute prête `ghcr.io/crchlnn/aisseastats` (arm64 et amd64), utilisée par défaut : `install.sh` la télécharge (environ une minute) et ne construit l'image sur la machine que si le téléchargement échoue ; `./install.sh --build` la construit toujours. Mise à jour : `docker compose pull && docker compose up -d`, ou `docker compose up -d --build` comme avant ; les deux peuvent alterner sur la même station
- `AISSEASTATS_VERSION` dans `.env` fixe une étiquette d'image (`1.1`, `1.1.2`…) ; vide = dernière version
- Installation sans Git documentée (`docker-compose.yml` et `.env` seulement), ainsi que les outils de mise à jour automatique comme Watchtower
- Publication de l'image : vérifie que l'étiquette Git correspond à la version, `latest` seulement pour les versions finales (pas les bêtas), `edge` pour un lancement manuel sur main, plus d'attestation affichée comme plateforme « unknown »

Améliorations
- Top navires et habitués : 10, 20, 50 ou 100 par page (mémorisé), avec pages précédente / suivante ; retour à la page 1 quand la période ou le classement change
- Liste des navires d'une barre : tri par messages (par nom pour une heure) ou par distance ; un clic sur une tranche de distance ne liste que ses navires (jusqu'à 300 par tranche), un second clic les montre tous
- Dans cette liste, les distances sont arrondies vers le bas : un navire à 19,96 NM s'affiche 19,9 NM à côté de son carré « < 20 NM »

Pas de migration de base de données.

## 1.1.1 — 10/10/2026

Améliorations
- Liste des navires d'une barre du graphique (heure, jour ou mois) : un carré de couleur indique la tranche de distance de chaque navire, aux couleurs du graphique, avec sa distance maximale ; les totaux par tranche de toute la barre s'affichent en haut
- Portée par direction : l'infobulle nomme le navire qui détient le record de chaque secteur, avec sa date et son heure (pour la période et le record absolu)
- Navires les plus lointains : heure du record à côté de son jour

Base de données : migration 006 (heure de chaque record de portée ; les records des 30 derniers jours retrouvent leur heure à partir des positions échantillonnées quand l'une correspond), appliquée automatiquement.

## 1.1.0 — 10/10/2026

Nouvelles statistiques
- Graphique des navires par tranche de distance (moins de 20 NM, 20 à 50 NM, 50 NM et plus, inconnue), sur 48 h, par jour et par mois
- Jours de propagation exceptionnelle (conduits troposphériques) signalés sur le graphique, avec un lien vers les prévisions ; navires les plus lointains de la période avec jour et direction
- Habitués : les navires qui reviennent le plus régulièrement ; temps entre deux passages (moyen, minimum, maximum) sur la fiche navire
- Heures d'affluence : navires en moyenne par jour de la semaine et par heure (fuseau de la station)
- Réception de la station : bande heure par heure sur les 14 derniers jours, part des heures avec messages et liste des interruptions

Base de données : migration 005 (distance par navire et par heure ; les 48 dernières heures sont reconstituées à partir des positions), appliquée automatiquement.

## 1.0.0-beta.8 — 06/10/2026

Nouveautés
- La capture de débogage écrit aussi un fichier JSON Lines daté (`capture_AAAAMMJJ_HHMMSS.jsonl`), en direct et sans troncature, listé dans l'admin avec téléchargement et suppression ; conservé 30 jours. Contribution de @Phil353556 (pull request #1)
- Fiche navire : lien vers le navire sur aiscatcher.org (le site de la communauté AIS-catcher)

Corrections
- Lien MarineTraffic retiré : MarineTraffic n'ouvre plus un navire à partir de son MMSI, ni par adresse ni par recherche (ses pages utilisent un identifiant interne)
- Fichiers de capture : volume Docker `debug-logs` monté sur `/data/debug`, accessible en écriture par PHP et conservé lors des mises à jour, sans réglage manuel ; tests du fichier de capture

Documentation
- Le README renvoie à la référence des champs JSON d'AIS-catcher

## 1.0.0-beta.7 — 30/09/2026

Nouveautés
- Admin, « Débogage : messages reçus » : enregistre les messages bruts de quelques navires (ou de tous pendant 1 heure), les affiche par navire et par type AIS, et les télécharge en JSON. S'arrête tout seul ; effacé après 7 jours
- Fiche navire : quand le nom manque, explique qu'il n'a pas encore été reçu (message d'identité AIS type 5 ou 24)

Changements
- Graphique des navires : 30 et 90 jours affichent toujours 30 et 90 barres, et 1 an 12 mois, même sur une station récente (les jours vides ne sont plus masqués)

Base de données : migration 004 (table de capture de débogage), appliquée automatiquement.

## 1.0.0-beta.6 — 30/09/2026

Nouveautés
- Alertes (admin) : un message quand aucun message AIS n'a été reçu depuis N minutes (30 par défaut), un autre quand la réception revient. Canaux : ntfy, Telegram, webhook (contenu lisible par Discord, Slack, Mattermost, Gotify, Home Assistant) et e-mail par SMTP (STARTTLS ou SSL/TLS). « Envoyer un test » donne le résultat de chaque canal
- URL heartbeat facultative (healthchecks.io, Uptime Kuma…), appelée toutes les 5 minutes tant que la réception fonctionne, pour être prévenu quand la station elle-même est éteinte
- Navigation intérieure : le type de navire est tiré des données AIS Inland (code ERI) en attendant le message statique du navire ; les péniches n'apparaissent plus en « Type non déclaré »

Changements
- Admin : la tuile « Base de données » devient « Données (tables) », avec l'explication de la taille plus grande du volume Docker de MariaDB (journal de transactions de taille fixe)
- Admin : la liste des zones tient sur un téléphone
- README : captures d'écran
- CI : actions/checkout v5 et machines Ubuntu 24.04 ; le test de fumée part d'une base vide

Pas de migration de base de données.

## 1.0.0-beta.5 — 30/09/2026

Retours du deuxième jour de tests.

Nouveautés
- Dictionnaire des destinations (admin) : regroupez les variantes d'un port sous un seul nom, par exemple « SAINT-MALO, ST-MALO, FR SML » → FRSML. L'admin liste les destinations reçues sur les 90 derniers jours, avec un raccourci « Regrouper… »
- Les destinations sans signification (« 0 », « Q », « NONE »…) s'affichent « Inconnue »
- Clic sur une barre du graphique des navires : liste des navires de cette heure, ce jour ou ce mois

Changements
- Portée maximale plausible portée de 200 à 1 500 NM par défaut (jusqu'à 3 000) : la propagation troposphérique amène des messages de plus de 1 000 NM. Au-delà de 50 NM, une position ne compte pour les records de portée que si le même navire a été reçu peu avant à une position cohérente
- Mention « vie privée » liée au MMSI retirée de la documentation (un MMSI identifie un navire, pas une personne)
- Historique des versions dans le README (anglais et français) et journal des modifications en français

Base de données : migration 003 (portée 200 → 1 500 NM si l'ancienne valeur par défaut était encore en place), appliquée automatiquement.

## 1.0.0-beta.4 — 30/09/2026

Retours des deux premières stations.

Corrections
- Tuiles de carte « Access blocked » (OpenStreetMap) : la page envoie désormais son origine comme Referer
- Le graphique des navires pouvait rester vide après un changement de période sur certains navigateurs : les graphiques ne sont plus animés et sont mis à jour sur place
- Installation : les gestionnaires de mots de passe ne proposent plus d'enregistrer la longitude comme identifiant
- La carte ne se recentre plus à chaque actualisation automatique

Nouveautés
- Un seul sélecteur de période pour toute la page (48 h, 7 j, 30 j, 90 j, 1 an, tout) ; le graphique des navires choisit des barres par heure, jour ou mois
- La dernière période et le choix du « Top navires » sont mémorisés
- Le graphique 48 h affiche la date sous chaque minuit, avec un séparateur
- Actualisation automatique : état chaque minute, le reste toutes les 5 minutes, avec l'heure de la dernière mise à jour
- Clic sur un type de navire, un pavillon, une route ou une destination pour lister ses navires
- Types et pavillons de la flotte en barres lisibles sur téléphone, avec noms de pays et drapeaux plus grands
- Destinations déclarées fusionnées quand elles ne diffèrent que par des espaces ou de la ponctuation (« FR SML » = « FRSML »)
- Photos : vos propres photos (admin), puis Wikimedia Commons et Wikidata par IMO ou MMSI ; lien ShipSpotting
- L'installation peut pré-remplir la station depuis le `config.json` d'AIS-catcher et reprend le fuseau horaire du navigateur
- Aide champ par champ pour la sortie HTTP d'AIS-catcher, avertissement pour les adresses .local
- README : mise à jour, dépannage, sauvegarde et restauration

Base de données : migration 002 (photos de navires, cache de recherche de photos), appliquée automatiquement.

## 1.0.0-beta.3 — 29/09/2026

- Pavillon déduit du MMSI quand AIS-catcher ne l'envoie pas
- « Pavillon rare » seulement à partir de 100 navires connus (réglable)
- Instructions AIS-catcher plus claires à la fin de l'installation
- Note de cadrage rendue neutre pour le dépôt public

## 1.0.0-beta.2 — 29/09/2026

- Correction : l'assistant d'installation et les formulaires de l'admin échouaient avec « Invalid form token » sous Docker (session démarrée après l'envoi de la page)
- Test de fumée dans la CI : installation, connexion admin et réception
- Coordonnées d'exemple neutres dans l'installation
- Durée d'installation indiquée (5 à 10 min sur un Raspberry Pi)
- `install.sh` vérifie la mémoire et l'espace disque

## 1.0.0-beta.1 — 29/09/2026

Première version de test.

- Réception depuis la sortie HTTP d'AIS-catcher (protocoles AISCATCHER et LIST, gzip, Basic ou jeton Bearer)
- Navires, statistiques horaires et journalières, positions échantillonnées, passages, portée par secteur de 10°
- Routes déduites des passages, secteurs de boussole ou zones nommées
- Règles de navires remarquables et liste de surveillance
- Page de statistiques (FR/EN, clair/sombre, mobile) avec fiche navire et photos Wikimedia Commons
- Assistant d'installation et page d'administration
- Docker Compose : MariaDB 11, lighttpd + PHP-FPM 8.3, worker en arrière-plan
- Simulateur de trafic de démonstration et tests sans dépendance
