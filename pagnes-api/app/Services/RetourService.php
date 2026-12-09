<?php

namespace App\Services;

use App\Exceptions\RegleMetierException;
use App\Models\Client;
use App\Models\LigneVente;
use App\Models\Mouvement;
use App\Models\Retour;
use App\Models\RetourLigne;
use App\Models\User;
use App\Models\Variante;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;

/**
 * Retour partiel : le client rapporte une partie des articles d'un ticket.
 *
 * Montant rendu = net encaissé des articles rendus (au prorata de la ligne : remises et points compris).
 * Il réduit d'abord ce qui reste dû sur la vente ; le reste est remboursé (espèces, Flooz, T-Money, carte)
 * ou crédité en avoir sur le compte du client. Les articles reviennent en stock (sauf la part qui n'en était
 * pas sortie, vente hors ligne sur stock vide), les points gagnés sur ces articles sont retirés.
 */
class RetourService
{
    /**
     * @param  array<int, array{ligne_id: int, quantite: float}>  $articles
     * @param  string  $dedommagement  'remboursement' ou 'avoir' (pour ce qui dépasse le reste dû)
     */
    public function retourner(Vente $vente, User $par, array $articles, string $dedommagement, ?string $mode, string $motif): Retour
    {
        if (trim($motif) === '') {
            throw new RegleMetierException('Le motif est obligatoire.');
        }
        if (! in_array($dedommagement, ['remboursement', 'avoir'], true)) {
            throw new RegleMetierException('Choisissez un remboursement ou un avoir.');
        }
        $articles = array_values(array_filter($articles, fn ($a) => (float) ($a['quantite'] ?? 0) > 0));
        if (! $articles) {
            throw new RegleMetierException('Indiquez au moins un article rendu.');
        }

        return DB::transaction(function () use ($vente, $par, $articles, $dedommagement, $mode, $motif) {
            $vente = Vente::lockForUpdate()->findOrFail($vente->id);
            if ($vente->statut !== 'validee') {
                throw new RegleMetierException('Cette vente est annulée.');
            }
            $client = $vente->client_id ? Client::whereKey($vente->client_id)->lockForUpdate()->first() : null;
            $lignes = LigneVente::where('vente_id', $vente->id)->lockForUpdate()->get()->keyBy('id');

            // Quantités, montants et stock rendus, ligne par ligne.
            $calcul = [];
            foreach ($articles as $a) {
                $ligne = $lignes->get((int) $a['ligne_id']);
                if (! $ligne) {
                    throw new RegleMetierException('Article introuvable sur ce ticket.');
                }
                $q = round((float) $a['quantite'], 2);
                $restant = round((float) $ligne->quantite - (float) $ligne->quantite_retournee, 2);
                if ($q > $restant + 0.001) {
                    throw new RegleMetierException('« :produit — :coloris » : au plus :n à rendre.', [
                        'produit' => $ligne->libelle, 'coloris' => $ligne->coloris, 'n' => rtrim(rtrim(number_format($restant, 2, ',', ''), '0'), ','),
                    ]);
                }
                $toutRendu = abs($q - $restant) < 0.001;
                $dejaRendu = RetourLigne::where('ligne_vente_id', $ligne->id)->selectRaw('COALESCE(SUM(montant), 0) as m, COALESCE(SUM(cout), 0) as c')->first();
                $part = $q / (float) $ligne->quantite;
                // Dernier retour de la ligne : le solde exact, pour que les arrondis ne s'accumulent pas.
                $montant = $toutRendu ? (int) $ligne->net - (int) $dejaRendu->m : (int) round((int) $ligne->net * $part);
                $cout = $toutRendu ? (int) $ligne->cout - (int) $dejaRendu->c : (int) round((int) $ligne->cout * $part);
                $sortiDuStock = round((float) $ligne->quantite_stock - (float) $ligne->manque_stock - (float) $ligne->stock_retourne, 2);
                $stock = $toutRendu ? $sortiDuStock : min($sortiDuStock, round((float) $ligne->quantite_stock * $part, 2));
                $calcul[] = ['ligne' => $ligne, 'q' => $q, 'montant' => max(0, $montant), 'cout' => max(0, $cout), 'stock' => max(0, $stock)];
            }

            $montant = array_sum(array_column($calcul, 'montant'));
            $detteReduite = min($montant, (int) $vente->reste_du);
            $reste = $montant - $detteReduite;
            if ($reste > 0 && $dedommagement === 'avoir' && ! $client) {
                throw new RegleMetierException('Un avoir se crédite sur le compte d’un client : cette vente n’en a pas.');
            }
            if ($reste > 0 && $dedommagement === 'remboursement' && ! in_array($mode, CompteClientService::MODES, true)) {
                throw new RegleMetierException('Choisissez le moyen de remboursement.');
            }
            $points = $client && (int) $vente->total > 0
                ? min((int) $vente->points_gagnes, (int) floor((int) $vente->points_gagnes * $montant / (int) $vente->total))
                : 0;

            $retour = Retour::create([
                'tenant_id' => $vente->tenant_id, 'boutique_id' => $vente->boutique_id, 'vente_id' => $vente->id,
                'montant' => $montant, 'dette_reduite' => $detteReduite,
                'montant_rembourse' => $reste > 0 && $dedommagement === 'remboursement' ? $reste : 0,
                'montant_avoir' => $reste > 0 && $dedommagement === 'avoir' ? $reste : 0,
                'paiement_mode' => $reste > 0 && $dedommagement === 'remboursement' ? $mode : null,
                'cout' => array_sum(array_column($calcul, 'cout')), 'points_retires' => $points,
                'motif' => trim($motif), 'user_id' => $par->id,
            ]);

            $variantes = Variante::whereIn('id', collect($calcul)->pluck('ligne.variante_id'))->lockForUpdate()->get()->keyBy('id');
            foreach ($calcul as $c) {
                $ligne = $c['ligne'];
                RetourLigne::create([
                    'retour_id' => $retour->id, 'ligne_vente_id' => $ligne->id, 'quantite' => $c['q'],
                    'quantite_stock' => $c['stock'], 'montant' => $c['montant'], 'cout' => $c['cout'],
                ]);
                $ligne->update([
                    'quantite_retournee' => round((float) $ligne->quantite_retournee + $c['q'], 2),
                    'stock_retourne' => round((float) $ligne->stock_retourne + $c['stock'], 2),
                ]);
                if ($c['stock'] > 0 && ($v = $variantes->get($ligne->variante_id))) {
                    $v->increment('stock', $c['stock']);
                    Mouvement::create([
                        'tenant_id' => $vente->tenant_id, 'boutique_id' => $vente->boutique_id, 'variante_id' => $v->id,
                        'type' => 'retour', 'quantite' => $c['stock'], 'user_id' => $par->id,
                        'motif' => 'Retour '.$vente->numeroAffiche().' — '.trim($motif), 'vente_id' => $vente->id,
                    ]);
                }
            }

            $vente->update([
                'reste_du' => (int) $vente->reste_du - $detteReduite,
                'montant_retourne' => (int) $vente->montant_retourne + $montant,
            ]);
            if ($client) {
                $compte = app(CompteClientService::class);
                $compte->operation($client, 'retour_dette', $detteReduite, $vente, $par, ['motif' => 'Retour '.$vente->numeroAffiche(), 'retour_id' => $retour->id]);
                $compte->operation($client, 'avoir_retour', (int) $retour->montant_avoir, $vente, $par, ['motif' => 'Avoir — retour '.$vente->numeroAffiche(), 'retour_id' => $retour->id]);
                app(FideliteService::class)->mouvement($client, 'annulation', -$points, $vente, $par, 'Points retirés — retour '.$vente->numeroAffiche());
            }

            return $retour->load('lignes');
        });
    }
}
