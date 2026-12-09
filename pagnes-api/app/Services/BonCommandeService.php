<?php

namespace App\Services;

use App\Exceptions\RegleMetierException;
use App\Models\BonCommande;
use App\Models\BonCommandeLigne;
use App\Models\Fournisseur;
use App\Models\Parametre;
use App\Models\User;
use App\Models\Variante;
use Illuminate\Support\Facades\DB;

/**
 * Bons de commande : brouillon (modifiable) → envoyé → réceptionné en une ou plusieurs fois.
 * Chaque réception est une entrée de stock (StockService::entree, mouvement `reception`) rattachée
 * au fournisseur et au bon, qui met aussi à jour le prix d'achat du produit (donc l'historique des prix).
 */
class BonCommandeService
{
    /** @param  array<int, array{variante_id: int, unite: string, quantite: float, prix_achat_pagne: ?int}>  $lignes */
    public function enregistrer(?BonCommande $bon, array $donnees, array $lignes, User $par): BonCommande
    {
        if ($bon && $bon->statut !== 'brouillon') {
            throw new RegleMetierException('Seul un bon en brouillon se modifie.');
        }
        $fournisseur = Fournisseur::query()->forCurrentContext($par)->whereKey($donnees['fournisseur_id'] ?? 0)->first();
        if (! $fournisseur) {
            throw new RegleMetierException('Fournisseur inconnu dans cette boutique.');
        }
        if (! $lignes) {
            throw new RegleMetierException('Ajoutez au moins un article.');
        }
        $variantes = Variante::query()->forCurrentContext($par)->with('produit')->whereIn('id', array_column($lignes, 'variante_id'))->get()->keyBy('id');
        foreach ($lignes as $l) {
            $v = $variantes->get((int) $l['variante_id']);
            if (! $v) {
                throw new RegleMetierException('Article introuvable.');
            }
            if ((float) $l['quantite'] <= 0) {
                throw new RegleMetierException('Indiquez une quantité valide.');
            }
        }

        return DB::transaction(function () use ($bon, $donnees, $lignes, $par, $fournisseur) {
            $valeurs = ['fournisseur_id' => $fournisseur->id, 'date_prevue' => $donnees['date_prevue'] ?? null, 'notes' => $donnees['notes'] ?? null];
            if ($bon) {
                $bon->update($valeurs);
                $bon->lignes()->delete();
            } else {
                // Même verrou que les ventes : deux bons créés en même temps n'ont jamais le même numéro.
                $p = Parametre::actuel($par);
                Parametre::whereKey($p->id)->lockForUpdate()->first();
                $numero = (int) BonCommande::where('tenant_id', $par->tenant_id)->where('boutique_id', $par->boutique_id)->max('numero') + 1;
                $bon = BonCommande::create($valeurs + [
                    'tenant_id' => $par->tenant_id, 'boutique_id' => $par->boutique_id, 'numero' => $numero,
                    'statut' => 'brouillon', 'user_id' => $par->id,
                ]);
            }
            foreach ($lignes as $l) {
                $bon->lignes()->create([
                    'variante_id' => (int) $l['variante_id'], 'unite' => $l['unite'], 'quantite' => round((float) $l['quantite'], 2),
                    'prix_achat_pagne' => isset($l['prix_achat_pagne']) && $l['prix_achat_pagne'] !== '' ? (int) $l['prix_achat_pagne'] : null,
                ]);
            }

            return $this->charger($bon);
        });
    }

    public function envoyer(BonCommande $bon): BonCommande
    {
        if ($bon->statut !== 'brouillon') {
            throw new RegleMetierException('Ce bon a déjà été envoyé.');
        }
        $bon->update(['statut' => 'envoye', 'envoye_le' => now()]);

        return $this->charger($bon);
    }

    /** @param  array<int, array{ligne_id: int, quantite: float}>  $receptions */
    public function recevoir(BonCommande $bon, array $receptions, User $par, StockService $stock): BonCommande
    {
        $receptions = array_values(array_filter($receptions, fn ($r) => (float) ($r['quantite'] ?? 0) > 0));
        if (! $receptions) {
            throw new RegleMetierException('Indiquez au moins une quantité reçue.');
        }

        return DB::transaction(function () use ($bon, $receptions, $par, $stock) {
            $bon = BonCommande::lockForUpdate()->with('fournisseur')->findOrFail($bon->id);
            if (! in_array($bon->statut, ['brouillon', 'envoye', 'partiel'], true)) {
                throw new RegleMetierException('Ce bon est clos : plus de réception possible.');
            }
            $lignes = BonCommandeLigne::where('bon_commande_id', $bon->id)->lockForUpdate()->get()->keyBy('id');
            foreach ($receptions as $r) {
                $ligne = $lignes->get((int) $r['ligne_id']);
                if (! $ligne) {
                    throw new RegleMetierException('Ligne introuvable sur ce bon.');
                }
                $q = round((float) $r['quantite'], 2);
                $reste = round((float) $ligne->quantite - (float) $ligne->quantite_recue, 2);
                if ($q > $reste + 0.001) {
                    throw new RegleMetierException('Plus que commandé : au plus :n à recevoir sur cette ligne. Le surplus se saisit en entrée de stock.', [
                        'n' => rtrim(rtrim(number_format($reste, 2, ',', ''), '0'), ','),
                    ]);
                }
                $variante = Variante::query()->forCurrentContext($par)->findOrFail($ligne->variante_id);
                $stock->entree($variante, $par, $ligne->unite, $q, $bon->fournisseur->nom, $ligne->prix_achat_pagne, 'Réception '.$bon->numero_affiche, [
                    'type' => 'reception', 'fournisseur_id' => $bon->fournisseur_id, 'bon_commande_id' => $bon->id,
                ]);
                $ligne->update(['quantite_recue' => round((float) $ligne->quantite_recue + $q, 2)]);
            }
            $complet = $lignes->every(fn ($l) => (float) $l->fresh()->quantite_recue + 0.001 >= (float) $l->quantite);
            $bon->update($complet
                ? ['statut' => 'recu', 'recu_le' => now(), 'envoye_le' => $bon->envoye_le ?? now()]
                : ['statut' => 'partiel', 'envoye_le' => $bon->envoye_le ?? now()]);

            return $this->charger($bon);
        });
    }

    /** Annuler (rien de reçu) ou clôturer (réception partielle : le reste ne viendra pas). */
    public function fermer(BonCommande $bon): BonCommande
    {
        if (in_array($bon->statut, ['recu', 'annule'], true)) {
            throw new RegleMetierException('Ce bon est déjà clos.');
        }
        $bon->update($bon->statut === 'partiel' ? ['statut' => 'recu', 'recu_le' => now()] : ['statut' => 'annule']);

        return $this->charger($bon);
    }

    public function charger(BonCommande $bon): BonCommande
    {
        return $bon->fresh(['fournisseur', 'utilisateur:id,nom', 'lignes.variante:id,produit_id,coloris,sku', 'lignes.variante.produit:id,nom,yards_par_pagne']);
    }
}
