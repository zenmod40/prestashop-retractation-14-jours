# Changelog — Rétractation Commande

Toutes les évolutions notables du module. Format inspiré de [Keep a Changelog](https://keepachangelog.com/fr/).

## [1.7.1] — 2026-12-11

### Ajouté
- **Bon de retour téléchargeable par le client.** Une fois sa demande validée, le client télécharge son bon de retour pré-rempli (commande, demande, produits, adresse et instructions de retour) depuis le détail de sa commande, depuis la page de rétractation ou avec le lien ajouté à l'e-mail de validation, utile si la pièce jointe a été bloquée ou si l'e-mail est lu sur téléphone. Le lien suit l'option « Joindre un bon de retour PDF ».
- **Bon de retour vierge à imprimer.** Un modèle à remplir à la main (nom, commande, produits), avec votre adresse et vos instructions de retour, est proposé sur la page de rétractation. Son adresse fixe, affichée en configuration, peut être ajoutée à vos CGV ou à une page CMS. Option « Proposer un bon de retour vierge », activée par défaut ; le PDF n'est produit qu'une fois et refait quand l'adresse ou les instructions de retour changent.
- **CGV en PDF jointes à l'e-mail de confirmation de commande.** Le contrat doit être confirmé au client sur un support durable, CGV et formulaire de rétractation compris (art. L221-13) ; un lien vers le site ne suffit pas. Le module joint votre page CGV en PDF, dans la langue de la commande, à côté de la facture, et la refait dès que vous modifiez la page. Option « Joindre les CGV en PDF à l'e-mail de confirmation de commande », désactivée par défaut ; si le PDF ne peut pas être produit, l'e-mail part comme avant et l'erreur est notée dans le journal.

### Corrigé
- **Le délai de 14 jours démarre à la réception, plus à la préparation.** PrestaShop renseigne la « date de livraison » d'une commande dès l'état « En cours de préparation » ou « Expédié ». Le module s'en servait : le délai pouvait démarrer plusieurs jours avant la réception du colis, et le bouton disparaître alors que le client était encore dans son délai légal. Le délai court désormais depuis l'entrée de la commande dans un état « Livré » de l'onglet Mapping des statuts (à défaut, l'état natif Livré).
- **Mapping automatique des statuts plus juste.** La détection classait « Livré » les états « En cours de préparation », « Expédié » et « En attente de paiement à la livraison ». Seuls les états qui désignent une réception sont maintenant classés « Livré » ; « Expédié » et les états de transport passent en « Expédié ». La mise à jour corrige le mapping des boutiques déjà installées et garde les états ajoutés à la main ; vérifiez l'onglet Mapping des statuts après la mise à jour.
- **Règles par groupe : les réglages ne se perdent plus à l'enregistrement.** Dès qu'un champ « Conditions » ou « Procédure de retour » était rempli avec l'éditeur, l'enregistrement rendait le jeu de règles illisible et tous les groupes revenaient sans message au jeu par défaut. Les règles enregistrées en 1.5 ou 1.6 avec un texte mis en forme sont à ressaisir.
- **Boutiques installées en 1.0 à 1.3 : les demandes s'enregistrent de nouveau.** Les mises à jour suivantes n'avaient jamais ajouté certaines colonnes de la table des demandes, et tout dépôt échouait. La mise à jour 1.7.1 les crée.
- **Une seule demande par envoi, même en double.** Deux envois simultanés pour la même commande (double clic, deux onglets) créaient deux demandes et deux retours produits pour les mêmes articles. Les dépôts d'une même commande sont maintenant traités l'un après l'autre.
- **Thème Hummingbird (PS 8.1+ et 9) : l'encart de rétractation s'affiche sur le détail de la commande**, avec le bouton et le statut de la demande, côté client connecté comme en suivi de commande invité.
- **Suivi de commande invité : le bouton « Se rétracter » fonctionne.** Il s'affichait mais ne réagissait pas au clic.
- **Commande éclatée en plusieurs commandes sous une même référence** (transporteurs ou entrepôts différents) : le parcours sans compte affiche chacune d'elles, plus seulement la première.
- **Photos trop lourdes : la demande n'est plus perdue en silence.** Le poids des photos est contrôlé avant l'envoi, selon les limites réelles du serveur, et le client peut corriger sans ressaisir sa demande. Si l'envoi dépasse malgré tout la limite du serveur, le client lit pourquoi rien n'a été envoyé. Une photo écartée (format ou poids) est signalée dans le message de confirmation. Le formulaire propose bien 4 photos, comme annoncé.
- **Motif du client conservé en entier.** Un « < » dans le texte (« taille <3 ») coupait tout ce qui suivait, dans la demande, l'accusé de réception et l'e-mail au service client. L'accusé PDF n'affiche plus non plus « <br /> » en toutes lettres dans un motif sur plusieurs lignes.
- **Délai de remboursement conforme à l'article L221-24.** Le module annonçait un remboursement « au plus tard 14 jours après récupération du bien ou réception de la preuve d'expédition ». La loi compte 14 jours à partir de la rétractation ; le vendeur peut seulement différer jusqu'à la récupération du bien ou la preuve de son expédition, la première de ces dates étant retenue. Formule corrigée partout : formulaire, accusé de réception, rappel des droits, e-mails, consigne du service client, procédure de retour par défaut et clause CGV dans les huit langues. La procédure de retour déjà enregistrée dans votre configuration n'est pas modifiée : relisez-la.
- **Plus de conditions de retour que la loi ne prévoit pas.** Le bon de retour n'est plus présenté comme obligatoire (« sans ce bon, votre retour ne pourra pas être accepté ») et la procédure par défaut n'exige plus l'emballage d'origine.
- **Produits exclus : le bouton reste disponible.** Les exceptions « hygiène » et « logiciels » (art. L221-28) ne jouent que si le bien a été descellé : une commande dont tous les produits sont exclus n'était plus rétractable du tout. Les produits exclus sont maintenant signalés dans le formulaire et le service client tranche. Pour un jeu de règles par groupe (retour commercial), l'exclusion reste bloquante. Le client lit aussi le motif exact quand une commande n'est pas éligible (délai expiré, demande déjà en cours, commande pas encore livrée…).
- **Délai réel affiché.** Une boutique qui accorde plus de 14 jours voyait encore « 14 jours » sur le détail de commande, dans le rappel des droits, les e-mails et la fiche du service client.
- **Commande non expédiée : promesse plus prudente.** Le texte « aucun retour de produit ne sera nécessaire » ajoute que la procédure de retour sera transmise si le client a déjà reçu sa commande (boutiques qui ne mettent pas leurs statuts à jour).
- **Accusé de réception par e-mail plus complet.** Il indique la date et l'heure de la demande, la liste des produits figure aussi dans la version texte, et la phrase sur le PDF joint n'apparaît que si le PDF est bien joint. « Livrée le : Non expédiée » devient « Livraison : Non expédiée ». Si l'e-mail n'a pas pu partir, le client ne lit plus qu'il l'a reçu : il est invité à noter sa référence et à télécharger son accusé.
- **Montant à rembourser de l'accusé : bons de réduction déduits.** L'estimation ne dépasse plus les sommes réellement payées ; une ligne « Réductions de la commande » apparaît quand la commande en comportait.
- **E-mails du service client dans la langue de la commande.** Validation, refus et remboursement partaient en français, ou dans la langue de l'employé. Le délai affiché (« jusqu'au … inclus ») est lui aussi traduit.
- **Adresse de retour : « & » ne s'affiche plus « &amp; »** dans l'e-mail, l'accusé et le bon de retour.
- **CSS personnalisé : le sélecteur « > » fonctionne**, il était enregistré sous une forme que le navigateur ignorait.
- **PS 1.7.6 à 1.7.8 : l'heure apparaît sur l'accusé et le bon de retour**, elle était perdue.
- **Traductions complétées** en anglais, allemand, espagnol, italien, néerlandais, polonais et portugais pour tout ce que voit le client : formulaire, accusé de réception, rappel des droits, bons de retour, messages d'erreur et e-mails du service client. Les libellés de la page de configuration restent en français.
- **Plus d'avertissement PHP « constant already defined » lors de la génération d'un PDF** (mode debug).
- **Un geste SAV n'est plus annulé par la fin d'un dépôt.** Si le service client traitait une demande pendant que le dépôt du client finissait d'enregistrer ses photos ou son accusé PDF, le statut pouvait revenir à « À vérifier ».

### Sécurité
- **Parcours sans compte réservé aux commandes passées sans compte.** Une commande passée avec un compte client se rétracte après connexion, comme le retour produit natif. Après 5 recherches infructueuses en 15 minutes, la recherche par e-mail et référence est suspendue quelques minutes.
- **Multi-boutique : chacun sa boutique.** La liste, la fiche et les gestes SAV ne montrent à un employé que les demandes des boutiques de son contexte. Côté client, une commande n'est accessible que depuis la boutique où elle a été passée, pour que l'accusé de réception porte l'identité du bon vendeur.
- **Bon de retour PDF : plus d'images distantes.** Une image placée dans les « Instructions spécifiques » faisait interroger son adresse par le serveur à chaque génération du bon. Le PDF ne garde que la mise en forme du texte ; l'e-mail est inchangé.
- **Une demande ne se modifie plus que par les gestes SAV.** Les actions génériques du back-office (enregistrement direct, suppression) restaient accessibles par une adresse construite à la main à un employé qui avait les droits de modification ou de suppression : elles permettaient de réécrire ou d'effacer une demande sans historique. Elles sont désormais refusées ; la demande et son historique restent la preuve de l'accusé de réception.

### Modifié
- **Pied de la page de configuration traduit**, en français ou en anglais selon la langue de l'employé, avec le badge de la charte TouchWeb pour une cybersécurité responsable, dont ZM40 est signataire, et un lien vers notre politique de sécurité. Le badge est livré dans le module : aucun appel externe. Composant commun ZM40 1.5.

## [1.7.0] — non publiée seule, incluse dans la 1.7.1

### Ajouté
- **Statut « Classée sans suite ».** Quand un client ouvre une demande puis ne donne plus de nouvelles, le service client peut la clore, qu'elle soit encore à vérifier ou déjà validée (« Conforme — procédure envoyée »). Aucun e-mail n'est envoyé au client ; une note interne facultative permet d'indiquer pourquoi (relances, échanges). Le retour produit natif lié passe dans un nouvel état, « Procédure close (sans suite) », créé par le module et traduit dans les huit langues : dans son espace client, le client lit que la procédure est close, pas que son retour est refusé. La commande redevient libre : si le client revient dans le délai légal, il peut déposer une nouvelle demande. Le statut est disponible dans le filtre de la liste des demandes.
- **Historique visible dans la fiche d'une demande.** Chaque changement de statut, enregistré depuis la 1.6.0, s'affiche désormais sous la demande : date, employé (ou client pour le dépôt), motif de refus ou note interne.
- **Encart rétractation sur la fiche commande du back-office.** En tête de la commande, l'employé voit les demandes de rétractation qui la concernent : référence, statut, date de dépôt, délai légal, dernière note interne et lien vers la fiche de la demande. L'encart est orange tant qu'une demande est à vérifier ou validée, et rappelle de ne pas expédier une commande rétractée avant son expédition. Il n'apparaît qu'aux employés qui ont accès à l'onglet des rétractations ; les gestes SAV restent dans la fiche de la demande.
- **`RetractationWorkflow::close()`** pour les modules tiers (Régie) : même geste que le back-office, code d'erreur `note_invalid` pour une note refusée. `RetractationWorkflow::API_VERSION` passe à 2.

### Corrigé
- **Plus de message d'erreur au client quand sa demande est bien enregistrée.** Si le serveur ne pouvait pas écrire l'accusé de réception PDF (droits du dossier `pdf/` du module), la génération du PDF coupait la réponse : le client lisait « Une erreur est survenue » alors que sa rétractation était enregistrée. Les étapes qui suivent l'enregistrement (retour natif, photos, accusé PDF, e-mails) ne peuvent plus interrompre la confirmation ; un échec est consigné dans Paramètres avancés > Logs avec sa cause. Même protection pour le bon de retour PDF côté back-office, et les réponses au navigateur ne sont plus faussées par un avertissement PHP affiché en mode debug.
- **Statut à jour juste après un geste SAV.** Après un clic sur « Conforme », « Refuser », « Remboursée » ou « Classer sans suite », la fiche affichait encore l'ancien statut et ses boutons jusqu'au rechargement de la page, alors que le geste était bien enregistré.

## [1.6.3] — 2026-10-07

### Modifié

- **Onglet « Modules ZM40 » toujours présent**, avec la liste des modules puis un interrupteur réseau, qui n'existait pas dans la configuration. Textes traduits dans les huit langues du module.
- **Interrupteur réseau coupé : la liste des modules reste affichée.** Il arrête seulement sa mise à jour depuis zm40.com ; avant, la liste disparaissait. Composant commun ZM40 1.4, qui n'affiche plus non plus le module dans sa propre liste.

## [1.6.2] — 2026-10-03

### Ajouté
- **Bon de retour PDF facultatif.** Nouvel interrupteur en configuration, « Joindre un bon de retour PDF ». Désactivé, l'e-mail de validation d'une demande part sans le bon de retour en pièce jointe et sans l'encadré qui invite le client à l'imprimer et à le coller sur le colis ; la procédure, l'adresse de retour et les instructions spécifiques restent dans l'e-mail. Utile aux boutiques qui n'exigent pas de bordereau à réception des colis. L'option est activée par défaut, à l'installation comme à la mise à jour : rien ne change sans action de votre part.

## [1.6.1] — 2026-09-30

### Sécurité
- **Correctif de sécurité, mise à jour recommandée.** Le motif saisi par le client était recopié sans être neutralisé dans le retour produit natif, que le back-office affiche tel quel : un client pouvait y placer du code exécuté dans le navigateur de l'employé qui ouvrait le retour. Le motif est désormais enregistré en texte brut (2000 caractères au plus) et neutralisé dans le retour natif ; le script de mise à jour neutralise aussi les motifs des retours déjà créés. Le détail sera publié ultérieurement dans une note de sécurité.
- **Droits des employés.** Accepter, refuser et marquer remboursée une demande exigent le droit de modification sur l'onglet Rétractations ; télécharger le PDF ou les photos, le droit de consultation. Un profil en lecture seule pouvait jusqu'ici effectuer ces gestes.

### Ajouté
- **Référence de commande dans SAV > Retours produits.** La liste native n'affichait que l'identifiant de la commande ; le module ajoute la colonne « Référence commande », filtrable.
- **Hook d'éligibilité `actionRetractationcommandeEligibility`.** Un autre module peut réclamer une commande dont il traite lui-même la rétractation (par exemple une marketplace, pour les commandes de ses vendeurs) : il reçoit la commande (`order`) et écrit son nom dans `claimed_by`. La commande n'a alors ni bouton ni dépôt ici ; le formulaire invité et le dépôt en ligne renvoient le client vers le vendeur. Constante `RetractationRequest::ELIGIBILITY_HOOK`.

### Corrigé
- **Parcours invité.** La recherche d'une commande par e-mail et référence finissait en erreur 500 depuis la 1.5.0 : les règles de retour du client étaient demandées avec la ligne de la commande au lieu de la commande.

## [1.6.0] — 2026-09-27

### Ajouté
- **Gestes SAV appelables hors back-office.** Accepter, refuser et marquer remboursée une demande passent désormais par une classe publique, `RetractationWorkflow`, que le back-office et l'application Régie (via son module `regiebridge`) appellent tous deux : mêmes e-mails, même bon de retour PDF, même synchronisation du retour natif, quel que soit le point d'entrée. La classe fonctionne depuis un contrôleur front ou la ligne de commande, l'employé étant passé en paramètre.
- **Historique des demandes.** Nouvelle table `retractation_request_history` : chaque changement d'état y est consigné avec l'employé, l'origine (back-office, Régie, dépôt client) et le motif d'un refus. Créée par le script de mise à jour pour les installations existantes ; les demandes déjà enregistrées ne sont pas touchées.

### Corrigé
- **Double geste.** Le contrôle « on n'accepte ou ne refuse qu'une demande à vérifier » n'existait que dans l'affichage : un double clic, ou un formulaire resté ouvert, renvoyait les e-mails et pouvait repasser une demande remboursée à l'état « acceptée ». La transition est maintenant contrôlée en base, dans la requête d'écriture elle-même : une demande déjà traitée n'est plus modifiée et aucun e-mail ne part. Le back-office affiche une erreur lisible.
- **E-mail « remboursée » d'une commande en cours d'acheminement.** Son introduction était choisie selon la date de livraison, absente pour une demande déposée pendant le transport : le client lisait « votre commande a été annulée avant expédition ». Elle suit désormais la phase d'expédition figée au dépôt, comme l'e-mail de validation.
- **Retour natif orphelin.** Le retour PrestaShop était créé avant la demande ; si l'enregistrement de la demande échouait, il restait seul dans SAV > Retours produits. La demande est désormais enregistrée d'abord.
- Le back-office signale quand l'e-mail au client n'a pas pu partir ou quand le bon de retour PDF n'a pas pu être généré, au lieu de confirmer en silence.

## [1.5.0] — 2026-09-03

### Ajouté
- **Règles de retour par groupe de clients.** Le droit de rétractation de quatorze jours est un droit du consommateur ; un professionnel n'en a pas, et ce qui s'applique à lui est la politique commerciale du marchand. Nouvel onglet « Règles par groupe » : chaque groupe suit le jeu par défaut (la configuration actuelle, inchangée) ou reçoit un jeu propre — délai en jours sans plancher légal, libellé du lien, titre et intitulé du formulaire, conditions affichées avant l'envoi, procédure envoyée après validation, catégories et produits exclus. Le jeu d'un client est choisi sur son groupe par défaut (`id_default_group`), le critère que PrestaShop utilise pour les prix. Un libellé de lien vide masque le lien à ce groupe (retours traités par contact).
- **Vocabulaire commercial pour un jeu par groupe** : page de demande, fenêtre de confirmation, détail de commande, badges de statut, messages de succès et e-mails ne parlent plus de rétractation ni du Code de la consommation. Les e-mails passent par un template neutre (`retour_notification`, FR et EN), sans accusé de réception PDF légal.

- **Choix du bloc de pied de page où insérer le lien.** Nouveau champ en configuration : le sélecteur CSS de la liste visée, par exemple `#footer_linklist_2 ul` ou `.ps-customeraccountlinks ul` pour le bloc « Votre compte ». Laissé vide (valeur par défaut), le comportement ne change pas : le lien est ajouté à la dernière liste de liens CMS du pied de page. Un sélecteur qui ne correspond à rien retombe sur ce comportement, puis sur le bloc autonome.

### Corrigé
- **Bouton absent de l'historique des commandes sur Hummingbird.** Le script ne reconnaissait la ligne de commande que sous forme de `<tr>` (thème classic) ou de bloc `.order`. Hummingbird — et donc ses thèmes enfants — rend l'historique comme une grille de `<div>` et `<span>` porteurs des rôles ARIA de tableau : aucune ligne trouvée, le bouton n'était jamais posé, sans la moindre erreur. Les lignes sont désormais reconnues par leur rôle `row` autant que par la balise, et la cellule d'actions sous ses trois noms (`.order-actions`, `.order__actions`, `.order-history__cell--actions`), avec repli sur la dernière cellule de la ligne — un `<div>` ajouté directement dans un `<tr>` n'était de toute façon jamais rendu.
- **Thème enfant de Hummingbird** : le lien de l'espace client utilisait le markup du thème classic quand le thème actif est un enfant de Hummingbird (nom différent). Le thème parent est désormais pris en compte.
- **Parcours invité : jeu de règles du client au lieu du jeu par défaut.** La page de demande calculait le jeu avant de retrouver la commande par e-mail et référence, sans le recalculer ensuite : un professionnel non connecté lisait « droit de rétractation » et quatorze jours, alors que l'envoi était validé sur son jeu — l'affichage annonçait une règle que le traitement ne suivait pas. Le jeu est désormais celui du client de la commande trouvée, comme au traitement.
- **Identifiant HTML en double dans l'espace client** : le lien portait un `id` fixe, alors que le hook d'affichage du compte client est rendu deux fois par page sur Hummingbird (grille du contenu et barre latérale). L'identifiant, référencé nulle part, a été retiré.

## [1.4.9] — 2026-08-26

### Corrigé
- **Lien de rétractation en pied de page invisible pour les visiteurs non connectés** : le lien n'était rendu qu'aux clients connectés, en contradiction avec sa description en configuration (« visible en pied de page de toutes les pages du site ») et avec l'exigence de visibilité de l'ordonnance n°2026-2. Un client passé par la commande invité ne le voyait donc jamais, alors que la page de rétractation gère ce parcours depuis l'origine (recherche de la commande par e-mail + référence). Le lien s'affiche désormais pour tous les visiteurs, connectés ou non, dès que l'option « Afficher le lien en pied de page » est activée. Aucun changement de configuration n'est nécessaire à la mise à jour.

## [1.4.8] — 2026-08-21

### Modifié
- **Licence : GPL v3 vers Open Software License 3.0 (OSL-3.0).** Le cœur de PrestaShop est publié sous OSL-3.0, licence notoirement incompatible avec la GPL quelle que soit sa version. Un module ne pouvant fonctionner sans le cœur, la combinaison des deux ne peut satisfaire les deux copyleft à la fois, ce qui plaçait quiconque redistribue une boutique dans une situation insoluble. L'OSL-3.0 lève l'ambiguïté, aligne le module sur la licence de l'écosystème, et conserve ce qui comptait : l'obligation d'attribution et le partage des modifications. Les versions déjà publiées restent régies par la licence sous laquelle elles ont été distribuées.

## [1.4.7] — 2026-08-21

### Corrigé
- **Erreur 500 sur les filtres de la liste des demandes** : la liste joint les tables `orders` et `customer`, ce qui rendait ambigus les noms de colonnes partagés. Filtrer sur « Référence » ou sur « Demandée le » provoquait une erreur SQL (`Column 'reference'/'date_add' in WHERE is ambiguous`), et la liste restait inaccessible tant que le filtre était mémorisé. Toutes les colonnes issues de la table du module sont désormais explicitement préfixées. Signalé par @PhenixInfo (#9, #10).

### Modifié
- **Libellé du rôle « Expédié » dans le mapping des statuts** : précisé en « Expédié (colis parti, non encore livré) ». Signalé par @alexandrebru83 (#11).
- **Aide de la matrice de mapping** réécrite en liste, et complétée sur le point qui prêtait à confusion : les statuts antérieurs à l'expédition ne se cochent dans aucune colonne, mais **la rétractation y reste possible** (option « Autoriser avant livraison », active par défaut, conformément à l'art. L221-18 dernier alinéa). Le module la traite alors comme une annulation, sans retour de marchandise et avec remboursement intégral.
- **Cohérence d'édition** : le module est désormais publié sous le seul nom d'éditeur **ZM40** (champ auteur PrestaShop, en-tête du fichier principal, panneau de configuration), l'atelier Magic Garden restant mentionné au titre de l'attribution et du copyright.
- **Documentation embarquée** (`docs/documentation.html`) : compatibilité corrigée en PrestaShop 1.7.6 → 9.x (elle annonçait encore 8.x et une version 1.0.0 périmée), et ajout d'une ligne décrivant le cas des statuts laissés non cochés.

## [1.4.6] — 2026-07-16

### Ajouté
- **Bon de retour PDF joint à l'e-mail d'acceptation** : à la validation d'une demande (produit livré ou en cours d'acheminement), un bon de retour au format PDF est généré et joint à l'e-mail. Le message invite explicitement le client à l'imprimer et à le coller sur l'extérieur du colis, condition d'acceptation par le service logistique.
- **Champ « Instructions spécifiques »** en configuration : texte affiché automatiquement dans l'e-mail d'acceptation ET sur le bon de retour PDF (mode d'emballage, numéro RMA à indiquer, transporteur ou point relais imposé…).
- **Photos client : 3 champs séparés** (« Photo 1 », « Photo 2 », « Photo 3 ») dans le formulaire, au lieu d'une sélection multiple obligatoire en une seule fois.

### Modifié
- **Visualisation des photos en back-office** : ouverture dans une fenêtre (lightbox) avec navigation précédente/suivante (souris et clavier) et compteur, au lieu d'un nouvel onglet par photo.
- **Quantité à retourner par défaut à 0** dans le formulaire : le client choisit explicitement les quantités à retourner, ce qui évite de sélectionner par erreur la totalité de la commande.
- **Bouton « Se rétracter »** : reprend désormais les classes de bouton du thème (`btn btn-secondary`) pour un rendu natif sur les thèmes personnalisés, tout en conservant le style par défaut du module.

### Corrigé
- **Compatibilité thème Hummingbird (PS 8.1+/9)** : le lien « Exercer mon droit de rétractation » dans l'espace client utilise désormais le markup du menu compte de Hummingbird (`.account-menu__link`) au lieu de la grille du thème classic, pour un affichage aligné sur les autres liens du menu.
- **Rendu sur les thèmes sans conteneur** : conteneur (`.container`) autour du contenu, alignement du fil d'ariane (breadcrumb) sur le conteneur du thème, style autonome du tableau des commandes éligibles (espacement des colonnes, en-tête, bordures) et espacement du titre de section — pour les thèmes qui ne stylent pas ces éléments.

## [1.4.5] — 2026-07-12

### Corrigé
- **Erreur 500 au dépôt d'une demande après mise à jour** : la colonne `photos` (introduite en 1.4.4) n'était créée qu'à l'installation, jamais lors d'une montée de version PrestaShop — d'où une erreur SQL « Unknown column 'photos' » sur les boutiques ayant migré. Ajout d'un script d'upgrade PrestaShop natif (`upgrade/upgrade-1.4.5.php`) qui crée la colonne pour toutes les mises à jour (idempotent).
- **Délai personnalisé non repris dans le formulaire** : pour une commande non encore livrée, le texte du délai affiché au client était figé à « 14 jours » au lieu de reprendre le délai configuré en back-office. Il utilise désormais la valeur réelle (`RETRACTATION_DELAY_DAYS`). Le cas des commandes livrées (qui affiche une date d'échéance) était déjà correct.

### Sécurité
- **XSS stocké en back-office** : le motif du client et le motif de refus étaient affichés sur la fiche de la demande sans échappement HTML. Un motif saisi côté client pouvait contenir du HTML/JS exécuté à l'ouverture de la fiche par un agent SAV. Les deux champs sont désormais échappés (`|escape:'html':'UTF-8'` avant `nl2br`), sans changement d'affichage pour les contenus légitimes.

## [1.4.4] — 2026-06-29

### Ajouté
- **Photos jointes par le client** : option permettant au client de joindre des photos (état du produit et de son emballage) lors de la demande de rétractation. Facultatif et jamais bloquant. Chaque image est validée par le système natif PrestaShop (`ImageManager`) **puis ré-encodée** (reconstruction à partir des pixels, ce qui détruit tout contenu malveillant éventuellement embarqué), stockée hors d'accès direct et consultable en back-office sur la fiche de la demande. Activable depuis la configuration (« Autoriser les photos »). Formats acceptés : JPG, PNG, WebP, GIF (jamais de SVG) ; 4 photos maximum, 4 Mo chacune.
- **Adresse de retour** : nouveau champ de configuration pour indiquer une adresse de retour distincte de celle de la boutique (centre logistique, entrepôt, prestataire…). Elle s'affiche sur l'accusé de réception PDF et dans la procédure de retour envoyée au client à l'acceptation. Laissé vide, l'adresse de la boutique est utilisée comme avant.

### Modifié
- La liste des autres modules ZM40 (écosystème) passe dans un **onglet dédié « Modules ZM40 »** de la page de configuration, au lieu d'un bloc en bas de page.

## [1.4.3] — 2026-06-25

### Ajouté
- **Sélecteur de catégories visuel** : la saisie des catégories exclues se fait désormais via un **arbre de catégories** (cases à cocher), avec un champ de **recherche instantanée** en haut qui filtre l'arborescence en direct — au lieu d'une liste d'IDs séparés par des virgules.
- **Sélecteur de produits avec recherche** : champ d'**autocomplétion** (recherche par nom ou référence, ajout/retrait sous forme d'étiquettes) pour les produits exclus, au lieu d'une liste d'IDs.
- **CSS personnalisé (front)** : nouveau champ en configuration permettant d'adapter typographie et couleurs des pages de rétractation à la charte graphique de la boutique, **sans accès FTP ni surcharge de thème** (injection sécurisée, anti-injection HTML).

### Modifié
- Les pages front du module **héritent explicitement** de la typographie du thème (boutons et champs inclus, qui ne suivaient pas la police du thème par défaut).

## [1.4.2] — 2026-06-25

### Ajouté
- **Header d'administration ZM40** : bandeau dégradé commun à la gamme ZM40 en haut de la page de configuration (nom du module, sous-titre, version, boutique).
- **Panneau « L'écosystème ZM40 »** : liste des autres modules ZM40 disponibles (open source et pro), alimentée par un feed distant anonyme et fail-silent — badge « Déjà installé » et bouton « Configurer » pour les modules présents sur la boutique. Désactivable comme tout appel réseau ZM40 (`ZM40_NET_ENABLED`).

### Corrigé
- **Compatibilité PrestaShop 9.1** : le contrôleur d'administration (Demandes) utilisait la méthode de traduction legacy `l()`, retirée des contrôleurs admin en PrestaShop 9 (erreur fatale `UndefinedMethodError`). Ajout d'une couche de compatibilité (délégation au natif sur 1.7/8, sinon à `Module::l()`).
- **Compatibilité PrestaShop 9.1** : appel à `Tools::displayDate()` avec 3 arguments dans le parcours de demande (accusé de réception) — la signature ne prend plus que 2 arguments en PrestaShop 9. Merci au contributeur ayant remonté ces deux points.

## [1.4.1] — 2026-06-25

### Corrigé
- **Parcours invité** : appel à une méthode inexistante `Validate::isOrderReference()` qui provoquait une erreur fatale lorsqu'un visiteur non connecté (sans compte) soumettait le formulaire de recherche par email + référence. Remplacé par la méthode native `Validate::isReference()`.

## [1.4.0] — 2026-06-20

### Modifié
- **Licence MIT → GPL v3.** Uniformisation avec le reste du catalogue open source ZM40 (CoolStats, ShortCodes, etc.). Le code reste libre ; les dérivés doivent désormais rester sous une licence GPL-compatible (copyleft fort) au lieu de pouvoir être close-sourcés. Les versions antérieures (1.0 à 1.3.1) restent disponibles sous MIT pour ceux qui les ont déjà téléchargées.
- Page de configuration BO : bloc « libre & open source » mis à jour (mention GPL v3 + lien vers zm40.com — recentrage sur la marque catalogue ZM40, la marque atelier Magic Garden reste mentionnée).

## [1.3.1] — 2026-06-15

### Ajouté
- **Onglet « Mapping des statuts »** dans la configuration (3 onglets : Configuration · Mapping des statuts · Clause CGV). Matrice interactive associant chaque statut de commande à un rôle :
  - **« Livré »** — démarre le délai légal de 14 jours, en complément du drapeau natif PrestaShop (le décompte peut partir de la date d'entrée dans un état mappé, via `order_history`).
  - **« Expédié (en cours d'acheminement) »** — colis parti mais non encore livré : le client peut refuser le colis ou le renvoyer (le délai de 14 jours ne démarre qu'à la livraison).
  - **« Bloquant »** — masque le bouton de rétractation, en plus des états annulé / remboursé / erreur (toujours bloquants).
- **Remplissage automatique dynamique** : détection de chaque statut via ses drapeaux PrestaShop (`shipped`, `delivery`, `paid`) et des mots-clés multilingues du nom (livré, expédié, annulé, remboursé, delivered, shipped, cancel…). Pré-rempli dès l'installation.
- Matrice avec pastille de couleur, nombre de commandes sur 12 mois, drapeaux, recherche, résumé en direct et détection de conflits.
- **3ᵉ parcours « en transit »** : textes adaptés (modal, accusé PDF, emails, écran SAV) pour une commande expédiée non encore livrée — « refusez le colis ou suivez la procédure de retour » au lieu de « annulation, rien à renvoyer ». Phase logistique figée au dépôt (colonne `shipping_phase`) et affichée au SAV. Nouvelles chaînes traduites dans les 8 langues.

### Modifié
- L'éligibilité s'appuie désormais sur une **date de livraison effective** (drapeau natif OU état mappé « Livré »), une **phase logistique** (livré / expédié / non expédié) et une **liste d'états bloquants** (3 natifs + mapping).
- La validation SAV envoie la procédure de retour pour les commandes livrées **et** en transit, et l'email d'annulation uniquement pour les commandes non expédiées.

## [1.3.0] — 2026-06-14

### Ajouté
- **Compatibilité PrestaShop 9** (déclaration de compatibilité étendue à 9.x).

### Modifié
- Suppression des appels dépréciés : formatage des prix via `Locale::formatPrice()` (au lieu de `Tools::displayPrice`), date du formulaire générée côté PHP (plus de `strftime` déprécié en PHP 8.1).

## [1.2.0] — 2026-06-14

### Ajouté
- **Multilingue** : interface (116 chaînes) et emails (6 × HTML/texte) traduits en EN, ES, DE, IT, NL, PT, PL.
- **Clause CGV** étendue aux 8 langues, affichée par langue installée dans la configuration.

## [1.1.0] — 2026-06-14

### Ajouté
- **Lien « Exercer mon droit de rétractation »** en pied de page (activable/désactivable, réservé aux clients connectés) et dans l'espace client.
- **Page dédiée** `/retractation` avec **parcours invité** (email + référence de commande).
- **Rétractation partielle** : sélection des produits et quantités dans la modal.
- **Référence non séquentielle type RMA** (RET-XXXXXXXX).
- **PDF enrichi** : logo, bloc « Boutique », références produits, prix, totaux, montant à rembourser, page 2 « Rappel de vos droits ».
- **Logo dans les emails**, email « rétractation remboursée », email « annulation avant expédition ».
- **Clause CGV bilingue** prête à copier.
- **Délai configurable** (14 jours minimum légal), **masquage du formulaire de retour natif** (option), badge de statut sur la ligne de commande.

### Corrigé
- Doublon du bouton sur « Mes commandes », bouton stylisé.
- Route `moduleRoutes` (page de rétractation en 404).
- Conservation de la table à la désinstallation (preuves légales).
- Validation défensive de `delivery_date` (NULL, `0000-00-00`, format invalide).
- Textes adaptatifs « avant expédition » (annulation) vs « après livraison » (retour produit) dans la modal, le PDF, les emails et l'écran SAV.
- Email/PDF sans mention superflue de l'email boutique ni virgule orpheline.

## [1.0.0] — 2026-06-13

### Ajouté
- Bouton « Se rétracter » dans l'espace client, affiché uniquement pendant le délai légal.
- Calcul du délai de 14 jours (départ le lendemain de la livraison, prolongation au premier jour ouvrable si échéance un samedi, dimanche ou jour férié français).
- Modal avec formulaire type de rétractation prérempli (annexe art. R221-1).
- Accusé de réception PDF + emails (client et SAV).
- Onglet back-office « SAV > Rétractations » adossé aux retours produits natifs (création + synchronisation des états).
- Configuration : email SAV, exclusions L221-28 (produits / catégories), texte de procédure de retour.
