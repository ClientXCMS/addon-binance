# Journal des modifications

Toutes les modifications notables de l'extension Binance Pay sont consignées ici.

Le format suit [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/) et le projet adhère au [versionnage sémantique](https://semver.org/lang/fr/).

## [1.0.1] - 2026-12-24

### Modifié

- Une facture est soldée quand la commande payée porte sa référence, son montant exact et sa devise.
- La référence d'une commande tient en 32 lettres et chiffres, le format attendu par Binance Pay.
- Les clés de l'API sont lues dans la configuration de l'extension, alimentée par `BINANCE_API_KEY` et `BINANCE_SECRET_KEY`.
- Quand Binance Pay ne crée pas la commande, le client revient sur sa facture, toujours payable, avec un message.
