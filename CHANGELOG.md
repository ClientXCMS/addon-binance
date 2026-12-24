# Journal des modifications

Toutes les modifications notables de l'extension Binance Pay sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [1.0.1] - 2026-12-24

### Modifié

- Une facture est soldée quand la commande payée porte sa référence, son montant exact et sa devise.
- La référence d'une commande tient en 32 lettres et chiffres, le format attendu par Binance Pay.
- Les clés de l'API sont lues dans la configuration de l'extension, alimentée par `BINANCE_API_KEY` et `BINANCE_SECRET_KEY`.
- Quand Binance Pay ne crée pas la commande, le client revient sur sa facture, toujours payable, avec un message.
- Une facture dans une monnaie que Binance Pay n'accepte pas comme monnaie de commande (BUSD, USDT et MBOX sont acceptées) reste payable par un autre moyen, et le client en est averti.
- Après un acompte réglé avec le solde, Binance Pay encaisse le reste à payer de la facture. Il faut ClientXCMS 2.18, une version plus ancienne garde le total.

### Après la mise à jour

- Aucune migration, aucun réglage.
- Un paiement en cours au moment de la mise à jour se vérifie à la main.
- Une boutique qui facture en euros, en dollars ou dans une autre monnaie fiduciaire peut masquer Binance Pay dans ses moyens de paiement.
