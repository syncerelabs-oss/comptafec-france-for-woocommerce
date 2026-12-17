=== ComptaFEC & SIRET France for WooCommerce ===
Contributors: syncerelabs
Tags: woocommerce, fec, comptabilite, siret, france
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export FEC 18 colonnes conforme DGFiP (art. A.47 A-1 du LPF) et champs B2B SIRET / TVA pour WooCommerce, compatible HPOS et Checkout Blocs.

== Description ==

ComptaFEC & SIRET France for WooCommerce permet aux boutiques WooCommerce francaises de produire un Fichier des Ecritures Comptables (FEC) structure sur 18 colonnes et de simplifier la saisie des coordonnees B2B au paiement.

**Fonctionnalites incluses gratuitement :**

* **Export FEC 18 colonnes conforme DGFiP** : en-tetes exacts (`JournalCode` a `Idevise`), encodage UTF-8, separateur tabulation ou pipe (`|`), dates `AAAAMMJJ`, montants au format decimal francais (virgule), nommage officiel `{SIREN}FEC{AAAAMMJJ}.txt`.
* **Controle d'equilibre pre-export** : verification automatique Debit = Credit au centime pres avant telechargement, prise en charge des commandes et des avoirs / remboursements.
* **Plan Comptable General (PCG) parametrable** : journal de ventes (`VE`), comptes `411000`, `707000`, `708500` et `445710` modifiables librement.
* **Champs B2B SIRET / SIREN et TVA intracommunautaire** : compatibles WooCommerce Checkout classique et Checkout Blocks, avec validation Luhn (y compris l'exception La Poste) et calcul automatique de la TVA francaise (`FRxx...`).
* **Auto-completion optionnelle via l'Annuaire officiel des Entreprises** : pre-remplissage de la raison sociale, de l'adresse et de la TVA sur demande du client.
* **Compatible HPOS (High-Performance Order Storage)** : lecture et stockage des metadonnees commandes via l'API WooCommerce native.

Une extension compagnon optionnelle (ComptaFEC Pro) propose des presets comptables (Pennylane, Sage 100, Cegid, EBP, ACD), la ventilation multi-taux PCG, les ecritures de rapprochement passerelles (Stripe, PayPal, PayPlug) et le recapitulatif TVA CA3 en CSV.

== External Services ==

Lorsque l'option d'auto-completion SIRET est activee dans les reglages et que le client clique sur le bouton de recherche au paiement, cette extension interroge l'API publique officielle francaise **API Recherche d'Entreprises** (`https://recherche-entreprises.api.gouv.fr/search`), operee par la DINUM (Etat francais).

* **Donnees transmises** : uniquement le numero SIREN (9 chiffres) ou SIRET (14 chiffres) saisi par le client. Aucune donnee personnelle client (nom, email, panier ou paiement) n'est envoyee.
* **Mise en cache** : les reponses publiques sont mises en cache localement pendant 24 heures via les transients WordPress.
* **Conditions d'utilisation** : https://annuaire-entreprises.data.gouv.fr/conditions-generales-utilisation
* **Politique de confidentialite** : https://annuaire-entreprises.data.gouv.fr/donnees-personnelles

L'auto-completion externe peut etre desactivee a tout moment dans ComptaFEC France > Reglages PCG & SIRET.

== Installation ==

1. Televersez l'archive `comptafec-france-for-woocommerce.zip` dans Extensions > Ajouter une extension, ou decompressez-la dans `/wp-content/plugins/comptafec-france-for-woocommerce/`.
2. Activez l'extension (WooCommerce 8.0+ requis).
3. Configurez votre SIREN et vos comptes PCG dans **ComptaFEC France > Reglages PCG & SIRET**.
4. Controlez et telechargez votre fichier FEC depuis **ComptaFEC France > Export FEC**.

== Frequently Asked Questions ==

= L'extension est-elle compatible avec HPOS et Checkout Blocks ? =
Oui. La compatibilite `custom_order_tables` (HPOS) et `cart_checkout_blocks` est declaree explicitement et testee.

= Le FEC exporte remplace-t-il mon expert-comptable ? =
Non. L'extension genere un export technique des ventes et avoirs WooCommerce au format 18 colonnes DGFiP pour accelerer l'import en comptabilite. La validation finale reste sous la responsabilite de l'entreprise et de son expert-comptable.

== Changelog ==

= 1.0.0 =
* Premiere version publique : export FEC 18 colonnes (commandes et avoirs), controle pre-export Debit = Credit, champs SIRET/TVA Classic & Checkout Blocks, auto-completion API Recherche d'Entreprises, compatibilite HPOS.
