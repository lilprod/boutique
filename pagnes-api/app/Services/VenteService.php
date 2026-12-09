<?php

namespace App\Services;

use App\Exceptions\RegleMetierException;
use App\Models\Client;
use App\Models\LigneVente;
use App\Models\Mouvement;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\Promotion;
use App\Models\User;
use App\Models\Variante;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;

/**
 * Reproduit côté serveur les actions `validerVente` et `annulerVente` de
 * src/store.tsx (Phase 1). Toute la logique de calcul (remise, marge) doit
 * rester identique des deux côtés : voir src/lib/calc.ts pour la référence.
 */
class VenteService
{
    /**
     * @param  array  $cart  [['variante_id' => int, 'unite' => 'pagne'|'yard'|'metre', 'quantite' => float, 'remise_type' => 'pct'|'fcfa', 'remise_valeur' => float], ...]
     * @param  array  $paiement  ['mode' => string, 'reference' => ?string, 'recu' => ?int]
     * @param  int  $pointsUtilises  points de fidélité du client échangés contre une remise
     * @param  array{vendue_le: \DateTimeInterface, total: int}|null  $horsLigne  vente encaissée sans réseau, envoyée plus tard
     *         par la tablette : heure réelle de la vente et montant encaissé. Les règles qui ont pu changer depuis (stock,
     *         unités autorisées, minimum, plafond de remise) ne bloquent plus : elles deviennent des anomalies signalées.
     * @param  string|null  $uuid  identifiant choisi par la tablette : un second envoi renvoie la vente déjà enregistrée
     * @param  array{paye?: ?int, avoir?: int, reservation?: bool}|null  $reglement  paiement partiel : montant payé tout de
     *         suite (absent = tout), avoir du client utilisé, et réservation (pagnes mis de côté jusqu'au paiement complet).
     *         Le reste devient une dette du client : plafonnée pour un vendeur, sauf réservation.
     */
    public function valider(User $vendeur, array $cart, ?int $clientId, string $remiseType, float $remiseValeur, array $paiement, int $pointsUtilises = 0, ?array $horsLigne = null, ?string $uuid = null, ?array $reglement = null): Vente
    {
        if ($uuid !== null && ($deja = Vente::query()->forCurrentContext($vendeur)->where('uuid', $uuid)->first())) {
            return $deja->load('lignes', 'client', 'vendeur:id,nom');
        }
        $venduLe = null;
        if ($horsLigne !== null) {
            $venduLe = \Illuminate\Support\Carbon::instance($horsLigne['vendue_le']);
            if ($venduLe->isFuture()) {
                $venduLe = now(); // horloge de la tablette en avance
            }
            if ($venduLe->lessThan(now()->subDays(30))) {
                throw new RegleMetierException('Vente hors ligne de plus de 30 jours : à saisir à la main par l’administrateur.');
            }
            if ($pointsUtilises > 0) {
                throw new RegleMetierException('Les points de fidélité ne s’utilisent pas hors ligne.');
            }
            if ($reglement !== null && (($reglement['avoir'] ?? 0) > 0 || ($reglement['paye'] ?? null) !== null || ! empty($reglement['reservation']))) {
                throw new RegleMetierException('Crédit, avoir et réservation ne se font pas hors ligne.');
            }
        }
        $anomalies = [];

        if (count($cart) === 0) {
            throw new RegleMetierException('Le panier est vide.');
        }
        foreach ($cart as $l) {
            if (($l['quantite'] ?? 0) <= 0) {
                throw new RegleMetierException('Indiquez une quantité valide.');
            }
        }

        // Un solde inactif depuis trop longtemps est perdu avant tout usage. Transaction à part :
        // l'expiration reste enregistrée même si la vente est ensuite refusée.
        if ($clientId !== null) {
            DB::transaction(function () use ($vendeur, $clientId) {
                $client = Client::query()->forCurrentContext($vendeur)->whereKey($clientId)->lockForUpdate()->first();
                if ($client) {
                    app(FideliteService::class)->expirerSiInactif($client, Parametre::actuel($vendeur));
                }
            });
        }

        return DB::transaction(function () use ($vendeur, $cart, $clientId, $remiseType, $remiseValeur, $paiement, $pointsUtilises, $horsLigne, $uuid, $venduLe, $reglement, &$anomalies) {
            // Verrou d'exclusion sur la ligne unique des paramètres : sérialise les ventes pour que
            // deux caisses n'obtiennent jamais le même numéro. Ordre fixe des verrous pour éviter les
            // interblocages : paramètres, puis client, puis stock (annuler() suit le même ordre).
            $parametres = Parametre::actuel($vendeur);
            $parametres = Parametre::query()->forCurrentTenant($vendeur)->forCurrentBoutique($vendeur)->whereKey($parametres->id)->lockForUpdate()->first();

            // Client verrouillé : son solde de points ne peut pas être dépensé deux fois en même temps.
            $client = null;
            if ($clientId !== null) {
                $client = Client::query()->forCurrentContext($vendeur)->whereKey($clientId)->lockForUpdate()->first();
                if (! $client) {
                    throw new RegleMetierException('Client introuvable dans cette boutique.');
                }
            }
            if ($pointsUtilises > 0) {
                if (! $parametres->fidelite_active) {
                    throw new RegleMetierException('Le programme de fidélité n’est pas activé dans cette boutique.');
                }
                if (! $client) {
                    throw new RegleMetierException('Choisissez le client dont les points sont utilisés.');
                }
                if ($pointsUtilises < $parametres->fidelite_seuil) {
                    throw new RegleMetierException('Il faut utiliser au moins :n points.', ['n' => $parametres->fidelite_seuil]);
                }
                if ($pointsUtilises > $client->points) {
                    throw new RegleMetierException('Solde insuffisant : :nom n’a que :n points.', ['nom' => $client->nom, 'n' => max(0, $client->points)]);
                }
            }

            // Verrouille les lignes de stock concernées pour éviter que deux caisses
            // ne vendent en même temps le dernier mètre du même coloris.
            $variantes = Variante::with('produit')->whereIn('id', array_column($cart, 'variante_id'))
                ->where('tenant_id', $vendeur->tenant_id)
                ->where('boutique_id', $vendeur->boutique_id)
                ->lockForUpdate()->get()->keyBy('id');

            $uniteStock = $parametres->unite_stock;
            $lignes = [];
            $besoins = []; // variante_id => quantité cumulée à décrémenter, dans l'unité de stock de la boutique
            $brutTotal = 0;
            $sousTotal = 0;
            $coutTotal = 0;

            foreach ($cart as $l) {
                $variante = $variantes->get($l['variante_id']);
                if (! $variante) {
                    throw new RegleMetierException('Article introuvable.');
                }
                // Hors ligne : les prix (vente et achat, donc la marge) qui étaient en vigueur à l'heure de la vente.
                $produit = $venduLe !== null ? $variante->produit->aLaDate($venduLe) : $variante->produit;
                $unite = $l['unite'];
                $libelle = Produit::libelleUnite($unite);
                if (! $parametres->autorise($unite) || ! $produit->vendAu($unite)) {
                    if ($horsLigne === null) {
                        throw $parametres->autorise($unite)
                            ? new RegleMetierException('« :produit » ne se vend pas au :unite.', ['produit' => $produit->nom, 'unite' => $libelle])
                            : new RegleMetierException('La vente au :unite n’est pas autorisée dans cette boutique.', ['unite' => $libelle]);
                    }
                    $anomalies[] = ['type' => 'unite', 'produit' => $produit->nom, 'unite' => $unite];
                }
                $prixUnitaire = $produit->prixPour($unite);
                $brut = (int) round($l['quantite'] * $prixUnitaire);
                $yards = $produit->yardsPour($unite, (float) $l['quantite']);
                $quantiteStock = $produit->quantitePour($unite, (float) $l['quantite'], $uniteStock);
                $cout = $produit->coutPourYards($yards);

                $besoins[$variante->id] = ($besoins[$variante->id] ?? 0) + $quantiteStock;
                $coutTotal += $cout;

                $lignes[] = compact('variante', 'produit', 'unite', 'yards', 'quantiteStock', 'prixUnitaire', 'brut', 'cout', 'l');
            }

            // Promotion d'abord (la plus avantageuse par ligne), puis la remise manuelle sur ce qui reste.
            $promos = $this->meilleuresPromotions($vendeur, $lignes, $venduLe);
            $promoTotal = 0;
            foreach ($lignes as $i => &$x) {
                $promo = $promos[$i] ?? null;
                $x['promotion'] = $promo['promotion'] ?? null;
                $x['remisePromo'] = $promo['montant'] ?? 0;
                $base = $x['brut'] - $x['remisePromo'];
                $x['total'] = $base - $this->montantRemise($base, $x['l']['remise_type'] ?? 'pct', $x['l']['remise_valeur'] ?? 0);
                $brutTotal += $x['brut'];
                $promoTotal += $x['remisePromo'];
                $sousTotal += $x['total'];
            }
            unset($x);

            // Toutes les lignes sont forcément au pagne ici : la somme des quantités a un sens.
            if ($parametres->vendUniquementAuPagne()) {
                $quantiteTotale = array_sum(array_map(fn ($l) => (float) $l['quantite'], $cart));
                if ($quantiteTotale + 0.001 < $parametres->quantite_min_panier && $horsLigne !== null) {
                    $anomalies[] = ['type' => 'minimum', 'quantite' => $quantiteTotale, 'minimum' => $parametres->quantite_min_panier];
                } elseif ($quantiteTotale + 0.001 < $parametres->quantite_min_panier) {
                    throw new RegleMetierException('Quantité minimale par vente : :n pagne(s).', [
                        'n' => rtrim(rtrim(number_format($parametres->quantite_min_panier, 2, ',', ''), '0'), ','),
                    ]);
                }
            }

            // Quantité vendue hors ligne qui n'est plus en stock, par coloris : elle ne sort pas du stock (jamais négatif).
            $manques = [];
            foreach ($besoins as $varianteId => $quantite) {
                $variante = $variantes->get($varianteId);
                if (round($quantite, 2) > (float) $variante->stock && $horsLigne !== null) {
                    // La vente a eu lieu : elle est enregistrée, le stock descend à 0 sans aller en dessous,
                    // et le manque est signalé à l'administrateur pour l'inventaire.
                    $manques[$varianteId] = round($quantite - max(0, (float) $variante->stock), 2);
                    $anomalies[] = [
                        'type' => 'stock', 'produit' => $variante->produit->nom, 'coloris' => $variante->coloris,
                        'manque' => $manques[$varianteId], 'unite' => $uniteStock,
                    ];
                } elseif (round($quantite, 2) > (float) $variante->stock) {
                    throw new RegleMetierException('Stock insuffisant pour :produit — :coloris : :stock :unite(s) disponible(s).', [
                        'produit' => $variante->produit->nom, 'coloris' => $variante->coloris, 'stock' => $variante->stock, 'unite' => Produit::libelleUnite($uniteStock),
                    ]);
                }
            }

            $remiseGlobale = $this->montantRemise($sousTotal, $remiseType, $remiseValeur);
            $total = $sousTotal - $remiseGlobale;
            // Remise effective (lignes + globale), comme lib/calc.ts::totaux : une remise de ligne compte
            // dans le plafond accordé aux vendeurs, pas une promotion, décidée par l'administrateur.
            $basePlafond = $brutTotal - $promoTotal;
            $remiseEffPct = $basePlafond > 0 ? (($basePlafond - $total) / $basePlafond) * 100 : 0;

            if (! $vendeur->estAdmin() && $remiseEffPct > $parametres->remise_max_vendeur + 0.001 && $horsLigne !== null) {
                $anomalies[] = ['type' => 'remise', 'pct' => round($remiseEffPct, 1), 'max' => $parametres->remise_max_vendeur];
            } elseif (! $vendeur->estAdmin() && $remiseEffPct > $parametres->remise_max_vendeur + 0.001) {
                throw new RegleMetierException('Remise trop élevée : au-delà de :max %, un administrateur est requis.', ['max' => $parametres->remise_max_vendeur]);
            }

            // Points de fidélité : un droit du client, hors plafond vendeur, déduit après toutes les remises.
            $remisePoints = $parametres->remisePourPoints($pointsUtilises);
            if ($remisePoints > $total) {
                throw new RegleMetierException('Trop de points pour ce ticket : au plus :n points.', [
                    'n' => $parametres->fidelite_valeur_point > 0 ? intdiv($total, $parametres->fidelite_valeur_point) : 0,
                ]);
            }
            $total -= $remisePoints;
            $pointsGagnes = $client ? $parametres->pointsGagnes($total) : 0;

            // Règlement : avoir du client, montant payé tout de suite, le reste en dette (crédit ou réservation).
            $avoir = (int) ($reglement['avoir'] ?? 0);
            $reservation = (bool) ($reglement['reservation'] ?? false);
            if ($avoir < 0) {
                throw new RegleMetierException('Montant d’avoir invalide.');
            }
            if ($avoir > 0) {
                if (! $client) {
                    throw new RegleMetierException('Choisissez le client dont l’avoir est utilisé.');
                }
                if ($avoir > max(0, (int) $client->solde)) {
                    throw new RegleMetierException('Avoir insuffisant : :nom dispose de :n FCFA.', ['nom' => $client->nom, 'n' => number_format(max(0, (int) $client->solde), 0, ',', ' ')]);
                }
                if ($avoir > $total) {
                    throw new RegleMetierException('L’avoir utilisé dépasse le total du ticket.');
                }
            }
            $paye = isset($reglement['paye']) ? (int) $reglement['paye'] : $total - $avoir;
            if ($paye < 0 || $paye > $total - $avoir) {
                throw new RegleMetierException('Le montant payé doit être compris entre 0 et :n FCFA.', ['n' => number_format($total - $avoir, 0, ',', ' ')]);
            }
            $credit = $total - $avoir - $paye;
            if (($credit > 0 || $reservation) && ! $client) {
                throw new RegleMetierException('Choisissez le client : il faut savoir qui paiera le reste.');
            }
            // Vente à crédit (les pagnes partent) : le vendeur reste sous le plafond fixé par l'administrateur.
            // Réservation : les pagnes restent en boutique jusqu'au paiement complet, pas de plafond.
            if ($credit > 0 && ! $reservation && ! $vendeur->estAdmin()) {
                $detteApres = max(0, -((int) $client->solde - $avoir - $credit));
                if ($detteApres > (int) $client->plafond_credit) {
                    throw new RegleMetierException('Plafond de crédit dépassé : :nom peut devoir au plus :max FCFA (dette actuelle : :dette FCFA).', [
                        'nom' => $client->nom, 'max' => number_format((int) $client->plafond_credit, 0, ',', ' '), 'dette' => number_format($client->dette(), 0, ',', ' '),
                    ]);
                }
            }

            $mode = $paiement['mode'];
            if ($paye > 0 && in_array($mode, ['flooz', 'tmoney'], true) && empty(trim($paiement['reference'] ?? ''))) {
                throw new RegleMetierException('La référence de la transaction est obligatoire pour le mobile money.');
            }
            $recu = $paiement['recu'] ?? null;
            // Hors ligne, le montant reçu a été contrôlé par la tablette sur son propre total : un écart est signalé plus bas.
            if ($horsLigne === null && $mode === 'especes' && $recu && $recu > 0 && $recu < $paye) {
                throw new RegleMetierException('Le montant reçu est inférieur au total.');
            }

            if ($horsLigne !== null && (int) $horsLigne['total'] !== $total) {
                $anomalies[] = ['type' => 'ecart', 'encaisse' => (int) $horsLigne['total'], 'calcule' => $total];
            }

            $numero = (int) (Vente::where('tenant_id', $vendeur->tenant_id)->where('boutique_id', $vendeur->boutique_id)->max('numero') ?? 0) + 1;

            $vente = Vente::create([
                'tenant_id' => $vendeur->tenant_id,
                'boutique_id' => $vendeur->boutique_id,
                'numero' => $numero,
                'vendeur_id' => $vendeur->id,
                'client_id' => $clientId,
                'sous_total' => $sousTotal,
                'remise_type' => $remiseType,
                'remise_valeur' => $remiseValeur,
                'remise_montant' => $remiseGlobale,
                'points_utilises' => $pointsUtilises,
                'remise_points' => $remisePoints,
                'points_gagnes' => $pointsGagnes,
                'total' => $total,
                'marge' => $total - $coutTotal,
                'paiement_mode' => $mode,
                'paiement_reference' => $mode === 'flooz' || $mode === 'tmoney' ? trim($paiement['reference']) : null,
                'paiement_recu' => $mode === 'especes' && $recu > 0 ? $recu : null,
                'montant_paye' => $paye, 'avoir_utilise' => $avoir, 'credit_accorde' => $credit, 'reste_du' => $credit,
                'reservation' => $reservation,
                'statut' => 'validee',
                'uuid' => $uuid,
                'hors_ligne' => $horsLigne !== null,
                'total_encaisse' => $horsLigne !== null ? (int) $horsLigne['total'] : null,
                'anomalies' => $anomalies ?: null,
                'synchronisee_le' => $horsLigne !== null ? now() : null,
            ]);
            if ($venduLe !== null) {
                // L'historique (tableau de bord, journal) garde l'heure réelle de la vente, pas celle de l'envoi.
                $vente->forceFill(['created_at' => $venduLe])->save();
            }

            // Remise globale et remise en points sont réparties sur les lignes : `net` est ce qui a été encaissé pour chacune.
            $nets = self::repartirRemise(array_column($lignes, 'total'), $remiseGlobale + $remisePoints);
            // Le manque d'un coloris est porté par ses dernières lignes : chaque ligne sait ce qu'elle a vraiment sorti du stock.
            $resteManque = $manques;
            $manqueLigne = [];
            foreach (array_reverse($lignes, true) as $i => $x) {
                $vid = $x['variante']->id;
                $m = min((float) $x['quantiteStock'], $resteManque[$vid] ?? 0);
                $manqueLigne[$i] = round($m, 2);
                if (isset($resteManque[$vid])) {
                    $resteManque[$vid] = round($resteManque[$vid] - $m, 2);
                }
            }
            foreach ($lignes as $i => $x) {
                LigneVente::create([
                    'tenant_id' => $vendeur->tenant_id,
                    'boutique_id' => $vendeur->boutique_id,
                    'vente_id' => $vente->id,
                    'variante_id' => $x['variante']->id,
                    'produit_id' => $x['produit']->id,
                    'proprietaire_id' => $x['produit']->proprietaire_id,
                    'libelle' => $x['produit']->nom,
                    'coloris' => $x['variante']->coloris,
                    'unite' => $x['unite'],
                    'quantite' => $x['l']['quantite'],
                    'yards' => $x['yards'],
                    'quantite_stock' => $x['quantiteStock'],
                    'manque_stock' => $manqueLigne[$i],
                    'prix_unitaire' => $x['prixUnitaire'],
                    'brut' => $x['brut'],
                    'remise_type' => $x['l']['remise_type'] ?? 'pct',
                    'remise_valeur' => $x['l']['remise_valeur'] ?? 0,
                    'promotion_id' => $x['promotion']?->id,
                    'promotion_libelle' => $x['promotion']?->nom,
                    'remise_promo' => $x['remisePromo'],
                    'total' => $x['total'],
                    'net' => $nets[$i],
                    'cout' => $x['cout'],
                ]);
                $sortie = round((float) $x['quantiteStock'] - $manqueLigne[$i], 2);
                if ($sortie <= 0) {
                    continue; // rien n'est sorti du stock pour cette ligne : pas de mouvement
                }
                $mouvement = Mouvement::create([
                    'tenant_id' => $vendeur->tenant_id,
                    'boutique_id' => $vendeur->boutique_id,
                    'variante_id' => $x['variante']->id, 'type' => 'vente', 'quantite' => -$sortie,
                    'user_id' => $vendeur->id, 'motif' => 'Vente '.$vente->numeroAffiche(), 'vente_id' => $vente->id,
                ]);
                if ($venduLe !== null) {
                    $mouvement->forceFill(['created_at' => $venduLe])->save();
                }
            }

            foreach ($besoins as $varianteId => $quantite) {
                $sortie = round($quantite - ($manques[$varianteId] ?? 0), 2);
                if ($sortie > 0) {
                    $variantes->get($varianteId)->decrement('stock', $sortie);
                }
            }

            if ($client) {
                $fidelite = app(FideliteService::class);
                $fidelite->mouvement($client, 'utilisation', -$pointsUtilises, $vente, $vendeur, 'Remise sur '.$vente->numeroAffiche());
                $fidelite->mouvement($client, 'gain', $pointsGagnes, $vente, $vendeur, 'Achat '.$vente->numeroAffiche());

                $compte = app(CompteClientService::class);
                $compte->operation($client, 'avoir_utilise', -$avoir, $vente, $vendeur, ['motif' => 'Avoir utilisé '.$vente->numeroAffiche()]);
                $compte->operation($client, 'credit', -$credit, $vente, $vendeur, [
                    'motif' => ($reservation ? 'Réservation ' : 'Crédit ').$vente->numeroAffiche(),
                ]);
            }

            return $vente->load('lignes', 'client', 'vendeur:id,nom');
        });
    }

    public function annuler(Vente $vente, User $utilisateur, string $motif): Vente
    {
        if (! $vente->belongsToCurrentContext($utilisateur)) {
            throw new RegleMetierException('Cette vente n’appartient pas à cette boutique.');
        }

        if (trim($motif) === '') {
            throw new RegleMetierException('Le motif est obligatoire.');
        }

        return DB::transaction(function () use ($vente, $utilisateur, $motif) {
            // Relit la vente sous verrou : deux annulations simultanées ne peuvent plus
            // restaurer le stock deux fois.
            $vente = Vente::lockForUpdate()->findOrFail($vente->id);
            if ($vente->statut === 'annulee') {
                throw new RegleMetierException('Cette vente est déjà annulée.');
            }
            // Après un retour, annuler en bloc rendrait une seconde fois stock, argent et points déjà rendus.
            if ((int) $vente->montant_retourne > 0) {
                throw new RegleMetierException('Cette vente a déjà eu un retour : enregistrez un retour pour les articles restants.');
            }

            // Même ordre de verrous que valider() : client avant stock.
            $client = $vente->client_id && ($vente->points_gagnes || $vente->points_utilises || $vente->avoir_utilise || $vente->credit_accorde || $vente->reservation)
                ? Client::whereKey($vente->client_id)->lockForUpdate()->first()
                : null;

            $vente->load('lignes');
            $variantes = Variante::whereIn('id', $vente->lignes->pluck('variante_id'))
                ->where('tenant_id', $vente->tenant_id)
                ->where('boutique_id', $vente->boutique_id)
                ->lockForUpdate()->get()->keyBy('id');

            // On restaure la quantité gelée à la vente (unité de stock d'alors), jamais `yards`
            // qui n'est qu'un pivot de calcul du coût.
            foreach ($vente->lignes as $ligne) {
                // Seul ce qui est vraiment sorti du stock y revient (une vente hors ligne a pu le trouver vide).
                $rendu = round((float) $ligne->quantite_stock - (float) $ligne->manque_stock, 2);
                if ($rendu <= 0) {
                    continue;
                }
                $variantes->get($ligne->variante_id)->increment('stock', $rendu);
                Mouvement::create([
                    'tenant_id' => $vente->tenant_id,
                    'boutique_id' => $vente->boutique_id,
                    'variante_id' => $ligne->variante_id, 'type' => 'annulation', 'quantite' => $rendu,
                    'user_id' => $utilisateur->id, 'motif' => 'Annulation '.$vente->numeroAffiche(), 'vente_id' => $vente->id,
                ]);
            }

            // Les points gagnés sont retirés (le solde peut devenir négatif s'ils ont déjà été dépensés),
            // les points utilisés sont rendus.
            if ($client) {
                $fidelite = app(FideliteService::class);
                $fidelite->mouvement($client, 'annulation', (int) $vente->points_utilises, $vente, $utilisateur, 'Points rendus — annulation '.$vente->numeroAffiche());
                $fidelite->mouvement($client, 'annulation', -(int) $vente->points_gagnes, $vente, $utilisateur, 'Points retirés — annulation '.$vente->numeroAffiche());

                // Compte : l'avoir utilisé est rendu et la dette effacée ; ce que le client a réglé ensuite sur
                // cette vente lui reste donc en avoir. Réservation abandonnée : l'acompte versé à la commande
                // aussi (vente ordinaire : l'argent payé à la caisse est rendu en main propre, comme avant).
                app(CompteClientService::class)->operation($client, 'annulation',
                    (int) $vente->avoir_utilise + (int) $vente->credit_accorde + ($vente->reservation ? (int) $vente->montant_paye : 0),
                    $vente, $utilisateur, ['motif' => 'Annulation '.$vente->numeroAffiche()]);
            }

            $vente->update([
                'reste_du' => 0,
                'statut' => 'annulee', 'annulation_date' => now(),
                'annulation_user_id' => $utilisateur->id, 'annulation_motif' => trim($motif),
            ]);

            return $vente;
        });
    }

    /**
     * Pour chaque ligne, la promotion en cours qui lui retire le plus. Le seuil de quantité
     * d'une promotion se compte sur toutes les lignes qu'elle vise (même unité, imposée à la
     * création). Miroir de lib/calc.ts::meilleuresPromotions.
     *
     * @return array<int, array{promotion: Promotion, montant: int}>
     */
    private function meilleuresPromotions(User $vendeur, array $lignes, ?\DateTimeInterface $le = null): array
    {
        $choix = [];
        foreach (Promotion::query()->forCurrentContext($vendeur)->enCours($le)->orderBy('id')->get() as $promo) {
            $visees = array_filter($lignes, fn ($x) => $promo->vise($x['produit'], $x['variante'], $x['unite']));
            if (! $visees) {
                continue;
            }
            $quantite = array_sum(array_map(fn ($x) => (float) $x['l']['quantite'], $visees));
            if ($quantite + 0.001 < $promo->quantite_min) {
                continue;
            }
            foreach ($visees as $i => $x) {
                $montant = $promo->montantPour($x['brut'], (float) $x['l']['quantite']);
                if ($montant > ($choix[$i]['montant'] ?? 0)) {
                    $choix[$i] = ['promotion' => $promo, 'montant' => $montant];
                }
            }
        }

        return $choix;
    }

    /**
     * Répartit la remise globale du ticket sur ses lignes, au prorata de leur total, en
     * entiers FCFA dont la somme vaut exactement la remise (méthode du plus fort reste).
     * Renvoie le net de chaque ligne, avec les mêmes clés que $totaux.
     *
     * @param  array<int|string, int>  $totaux
     * @return array<int|string, int>
     */
    public static function repartirRemise(array $totaux, int $remise): array
    {
        $base = array_sum($totaux);
        if ($remise <= 0 || $base <= 0) {
            return $totaux;
        }
        $parts = [];
        $restes = [];
        foreach ($totaux as $cle => $total) {
            $exact = $remise * $total / $base;
            $parts[$cle] = (int) floor($exact);
            $restes[$cle] = $exact - $parts[$cle];
        }
        arsort($restes);
        foreach (array_slice(array_keys($restes), 0, $remise - array_sum($parts), true) as $cle) {
            $parts[$cle]++;
        }
        $nets = [];
        foreach ($totaux as $cle => $total) {
            $nets[$cle] = $total - $parts[$cle];
        }

        return $nets;
    }

    /** Montant d'une remise appliquée à une base (entier FCFA, jamais supérieur à la base). Voir lib/calc.ts::remiseMontant. */
    private function montantRemise(int $base, string $type, float $valeur): int
    {
        $v = max(0, $valeur);
        $montant = $type === 'pct' ? round(($base * min($v, 100)) / 100) : round($v);

        return (int) min($base, $montant);
    }
}
