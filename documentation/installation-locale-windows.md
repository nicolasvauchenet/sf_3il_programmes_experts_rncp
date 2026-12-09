# Installation locale sur Windows (Docker)

Cette procédure installe l'application sur un PC Windows, dans Docker, avec la même image que la production. Vous n'avez pas besoin d'installer PHP, Composer ou Symfony sur le poste.

Le script `scripts/install-local.ps1` automatise toutes les étapes. Les commandes manuelles sont décrites plus bas, au cas où.

## Ce qui est installé

- un container `refrncp_local`, construit depuis `docker/Dockerfile` (FrankenPHP, PHP 8.4) ;
- le site, servi sur `http://localhost:8080` (le port peut être changé) ;
- une base SQLite dans `data/sf_3il_programmes_experts_rncp.db`, sur le disque du PC.

La configuration locale utilise `compose.local.yml` et `.env.docker.local`. Elle n'utilise pas `compose.yml` ni `.env.docker.prod`, qui servent à la production. L'installation locale n'expose pas les ports 80 et 443 et n'a pas besoin de certificats.

## Pré-requis

- Windows 10 ou 11, 64 bits ;
- [Docker Desktop](https://www.docker.com/products/docker-desktop/) installé, avec le moteur WSL 2 (choix par défaut) ;
- Git, pour récupérer le dépôt ;
- environ 2 Go d'espace disque libre pour l'image.

Après l'installation de Docker Desktop, lancez-le une première fois et acceptez ses conditions d'utilisation. Le script le démarre ensuite tout seul s'il est fermé.

## Récupérer le projet

Dans PowerShell :

```powershell
git clone <url-du-depot> sf_3il_programmes_experts_rncp
```

```powershell
cd sf_3il_programmes_experts_rncp
```

## Lancer l'installation

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\install-local.ps1
```

`-ExecutionPolicy Bypass` autorise ce script pour cette exécution seulement. Vous n'avez pas besoin de modifier la stratégie d'exécution de Windows.

Le script :

1. vérifie que Docker est installé et démarré, et le démarre si besoin ;
2. vérifie que le port choisi est libre ;
3. crée `.env.docker.local` avec un `APP_SECRET` aléatoire, s'il n'existe pas ;
4. crée les dossiers `data/referentiels`, `data/documents` et `var/backups/sqlite` ;
5. sauvegarde la base existante dans `var/backups/sqlite/` ;
6. construit l'image Docker (quelques minutes la première fois) ;
7. applique les migrations Doctrine ;
8. démarre le site et attend qu'il réponde ;
9. propose de créer un compte administrateur s'il n'en existe aucun.

À la fin, ouvrez `http://localhost:8080/connexion`.

### Options

| Option | Effet |
|---|---|
| `-Port 8081` | Sert le site sur un autre port (8080 par défaut). |
| `-ImportReferentiels` | Importe en base chaque dossier de `data/referentiels/` qui contient un `structure.json`. |
| `-CreateAdmin` | Crée un compte administrateur, ou passe un compte existant administrateur et change son mot de passe. |

Exemple :

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\install-local.ps1 -Port 8081 -ImportReferentiels -CreateAdmin
```

## Importer les référentiels

Vous avez deux possibilités :

- **depuis l'administration du site**, comme en production : connectez-vous avec un compte administrateur, puis allez dans Administration → Référentiels ;
- **depuis le script** : décompressez les archives JSON dans `data/referentiels/`, puis relancez le script avec `-ImportReferentiels`.

Structure attendue pour la seconde méthode :

```text
data/referentiels/
  eadl_2026-2027/
    structure.json
    modules/
    ...
  eris_2026-2027/
    structure.json
    ...
```

## Compte administrateur

L'inscription sur `/inscription` crée un compte en attente de validation par un administrateur. Sur une base vide, il faut donc créer le premier administrateur avec le script. Il vous demande l'e-mail, le nom complet et le mot de passe (8 caractères minimum). Le mot de passe n'est pas affiché à la saisie.

## Mettre à jour l'installation

Après un `git pull`, relancez simplement le script :

```powershell
git pull
```

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\install-local.ps1
```

Comme en production, le code est copié dans l'image au moment du build. Un `git pull` seul ne change donc pas le site qui tourne : il faut reconstruire l'image, ce que fait le script.

## Commandes utiles

Toutes ces commandes se lancent depuis le dossier du projet.

```powershell
docker compose -f compose.local.yml stop
```

```powershell
docker compose -f compose.local.yml start
```

```powershell
docker compose -f compose.local.yml logs -f app
```

```powershell
docker compose -f compose.local.yml exec app php bin/console doctrine:migrations:status --env=prod
```

Pour supprimer le container et l'image, en conservant les données de `data/` :

```powershell
docker compose -f compose.local.yml down --rmi local
```

## Installation manuelle (sans le script)

```powershell
New-Item -ItemType Directory -Force data\referentiels, data\documents, var\backups\sqlite
```

Créez `.env.docker.local` à la racine du projet avec ce contenu, en remplaçant `APP_SECRET` par une chaîne aléatoire de 32 caractères :

```dotenv
APP_ENV=prod
APP_SECRET=remplacez-moi
DEFAULT_URI=http://localhost:8080
DATABASE_URL="sqlite:////app/data/sf_3il_programmes_experts_rncp.db"
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0
MAILER_DSN=null://null
```

Puis :

```powershell
docker compose -f compose.local.yml build --pull app
```

```powershell
docker compose -f compose.local.yml run --rm app php bin/console doctrine:migrations:migrate --no-interaction --env=prod
```

```powershell
docker compose -f compose.local.yml up -d app
```

## Dépannage

**« Le port 8080 est déjà utilisé »** : un autre logiciel écoute sur ce port. Relancez avec `-Port 8081`.

**« Docker Desktop ne répond pas »** : ouvrez Docker Desktop, attendez que l'icône indique *Engine running*, puis relancez le script. Si Docker Desktop ne démarre pas, vérifiez que la virtualisation est activée dans le BIOS et que WSL 2 est installé (`wsl --install` dans un PowerShell administrateur).

**« l'exécution de scripts est désactivée sur ce système »** : vous avez lancé `.\scripts\install-local.ps1` directement. Utilisez la commande avec `powershell -ExecutionPolicy Bypass -File`.

**Le site affiche une erreur 500** : consultez les logs avec `docker compose -f compose.local.yml logs app`.

**Revenir à la base d'avant** : arrêtez le container, puis copiez la sauvegarde voulue de `var\backups\sqlite\` vers `data\sf_3il_programmes_experts_rncp.db`.

**Les fichiers de `data/` sont partagés avec un environnement PHP local** : si vous lancez aussi l'application avec `symfony serve`, les deux utilisent la même base SQLite dans `data/`. C'est pratique, mais pensez-y avant de tester une migration.
