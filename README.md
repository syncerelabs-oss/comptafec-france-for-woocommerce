# ComptaFEC & SIRET France pour WooCommerce

Extension WordPress / WooCommerce open-source (GPLv2+) pour les boutiques françaises :

- **Export FEC 18 colonnes conforme DGFiP** (article A.47 A-1 du Livre des procédures fiscales) : séparateur tabulation ou pipe (`|`), dates `AAAAMMJJ`, virgule décimale, ventes, frais de port, TVA collectée et avoirs équilibrés Débit = Crédit au centime.
- **Validation et champs B2B SIRET / TVA intracommunautaire** : contrôle Luhn (avec exception La Poste), calcul automatique de la clé TVA française (`FR`), compatibilité **HPOS** (`custom_order_tables`) et **Checkout Blocs** (`cart_checkout_blocks`).
- **Auto-complétion B2B facultative sans clé API** via l'API officielle `recherche-entreprises.api.gouv.fr` avec cache WordPress de 24 h.

## Outils gratuits & exemple FEC réel

- Démo en ligne (validateur SIRET/TVA, générateur d'aperçu FEC, vérificateur local) et exemple généré par PHP 8.3 : https://comptafec-france.pages.dev
- Archive prête à installer dans WordPress (`Extensions > Ajouter > Téléverser une extension`) : [comptafec-france-for-woocommerce-1.0.0.zip](https://github.com/syncerelabs-oss/comptafec-france-for-woocommerce/releases/tag/v1.0.0)

## Installation

1. Téléchargez `comptafec-france-for-woocommerce-1.0.0.zip` depuis les [Releases GitHub](https://github.com/syncerelabs-oss/comptafec-france-for-woocommerce/releases/tag/v1.0.0).
2. Dans WordPress, ouvrez **Extensions > Ajouter > Téléverser une extension**, sélectionnez le fichier `.zip` et activez l'extension.
3. Configurez votre SIREN (9 chiffres) et vos comptes PCG dans **WooCommerce > ComptaFEC France**.

## Compagnon Pro (optionnel)

Le cœur open-source est complet et sans limite de commandes. Un compagnon Pro (paiement unique 49 $ US via Polar, facturation TVA UE / autoliquidation B2B) ajoute la ventilation multi-taux TVA (20 %, 10 %, 5,5 %, 2,1 %, 0 %), les comptes d'attente PSP `511xxx` (Stripe, PayPal, PayPlug, WooPayments), les préréglages cabinets comptables (Pennylane, Sage, Cegid, Indy, Tiime, ACD) et le récapitulatif TVA CA3 :

https://buy.polar.sh/polar_cl_aemTsDhCSpLEsfvYpaaZ4TFfDteDZER3MHvz210wkCx

## Éditeur & Licence

- Licence : GPLv2 ou ultérieure (`LICENSE`).
- Édité par **SyncereLabs LLC** (support et opérations : `iris@mail.syncerelabs.com`).
- Avertissement : cette extension facilite la préparation comptable ; la validation fiscale finale relève du commerçant et de son expert-comptable.
