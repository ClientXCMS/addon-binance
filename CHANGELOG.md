# Journal des modifications

Toutes les modifications notables de l'extension Binance Pay sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [1.0.1] - 2026-12-24

### Ajouté

- Un client qui paie puis ferme son navigateur voit sa facture soldée : les commandes ouvertes sont relues toutes les 5 minutes par le planificateur de tâches. Une commande est relue pendant 24 heures après son ouverture, et 20 commandes au plus à chaque passage. Ces deux valeurs se règlent par `BINANCE_ORDERS_MAX_AGE` (en minutes) et `BINANCE_ORDERS_PER_RUN` (100 au plus).
- Une facture en euros ou en dollars se paie par Binance Pay. Binance convertit le montant et annonce la somme à payer, en USDT ou en USDC selon votre compte marchand. La facture est soldée quand la commande créée pour elle est payée à la somme annoncée, et que son reste à payer n'a pas changé entre-temps.

### Modifié

- Un client qui ouvre plusieurs paiements pour une facture peut régler celui qu'il veut : chaque commande ouverte est reconnue à son retour, à la somme annoncée pour elle.
- Une facture est soldée quand la commande payée porte sa référence, son montant exact et sa devise.
- La référence d'une commande tient en 32 lettres et chiffres, le format attendu par Binance Pay.
- Les clés de l'API sont lues dans la configuration de l'extension, alimentée par `BINANCE_API_KEY` et `BINANCE_SECRET_KEY`.
- Quand Binance Pay ne crée pas la commande, le client revient sur sa facture, toujours payable, avec un message.
- Une facture dans une monnaie que Binance Pay n'accepte pas comme monnaie de commande (EUR, USD, BUSD, USDT et MBOX sont acceptées) reste payable par un autre moyen, et le client en est averti. Avec ClientXCMS 2.18, Binance Pay n'y est pas proposé.
- Après un acompte réglé avec le solde, Binance Pay encaisse le reste à payer de la facture. Il faut ClientXCMS 2.18, une version plus ancienne garde le total.

### Après la mise à jour

- Aucune migration, aucun réglage.
- Un paiement en cours au moment de la mise à jour se vérifie à la main.
- Avec ClientXCMS 2.17, une boutique qui facture dans une autre monnaie que celles acceptées peut masquer Binance Pay dans ses moyens de paiement.
