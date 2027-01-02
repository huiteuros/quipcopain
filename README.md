# Quipcopain

Un jeu de soirée en français : chacun répond à des questions absurdes sur son téléphone, puis tout le monde vote pour la réponse la plus drôle sur le grand écran. De 3 à 12 joueurs, plus des spectateurs qui votent.

Les manches, les points, les temps et les questions sont réglables depuis l'écran hôte.

## Deux versions

| Dossier | Pour | Technique |
|---|---|---|
| `en-ligne/` | Jouer en ligne, avec des rooms et un pool de questions partagé | PHP 8.1+ et MySQL, sans dépendance |
| `quipcopain/` | Jouer chez soi, sur le même Wi-Fi | Node.js 18+, sans dépendance |

## Version en ligne

Elle fonctionne sur un hébergement mutualisé Apache.

1. Copiez `en-ligne/config.exemple.php` sous le nom `config.php`, puis indiquez les accès à la base et choisissez vos deux codes.
2. Envoyez le contenu de `en-ligne/` sur l'hébergement, fichiers `.htaccess` compris.
3. Ouvrez `/host.html` et créez une room. Les tables (préfixe `qc_`) et les questions de départ s'installent au premier appel.

| Page | Usage |
|---|---|
| `/` | Rejoindre une room |
| `/host.html` | Créer une room et afficher le grand écran |
| `/questions.html` | Ajouter des questions au pool |

Dans une question, `{joueur}` est remplacé par le pseudo d'un participant, et `{liste}` par une ou plusieurs valeurs tirées d'une liste définie par l'auteur de la question. Pendant le vote et le résultat, les joueurs peuvent liker la question : elle ressort alors plus souvent.

Une manche se joue en duels (deux joueurs par question), en trios (trois joueurs par question), tous sur la même question, ou en medley (un mélange des trois, avec trois questions par joueur). En duel, les deux auteurs ne votent pas ; dans les autres formats, tout le monde vote, mais pas pour soi.

Chaque manche peut aussi cacher une ou plusieurs quêtes, chacune sur la réponse d'un joueur (obtenir le vote d'un joueur précis, ne recevoir aucun vote, faire gagner le vote blanc ou gagner avec un seul mot), pour un bonus de 80 % des points de la question.

Le grand écran joue des bruitages fabriqués par le navigateur, avec un bouton pour couper le son.

Le **code copains** permet de créer une room et d'ajouter des questions. Le **code admin** permet aussi de voir et de supprimer les questions.

`config.php` contient des secrets : il est ignoré par Git et ne doit pas être publié.

## Version locale

Sous Windows, double-cliquez sur `quipcopain/lancer.bat`. Ailleurs :

```
node quipcopain/server.js
```

L'écran hôte est sur `http://localhost:3000/host`. Les joueurs ouvrent l'adresse affichée à l'écran.

## À propos

Inspiré de Quiplash. Ce projet n'est pas affilié à Jackbox Games.
