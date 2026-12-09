<?php

namespace App\Services;

use App\Exceptions\RegleMetierException;
use App\Models\Client;
use App\Models\OperationCompte;
use App\Models\User;
use App\Models\Vente;
use Illuminate\Support\Facades\DB;

/**
 * Seul point d'entrée qui fait varier le solde d'un client (avoir positif, dette négative) : chaque
 * variation est tracée dans operations_compte, avec le solde qui en résulte.
 */
class CompteClientService
{
    public const MODES = ['especes', 'flooz', 'tmoney', 'carte'];

    /** À appeler dans une transaction, la ligne du client étant verrouillée. */
    public function operation(Client $client, string $type, int $montant, ?Vente $vente, ?User $par, array $extra = []): ?OperationCompte
    {
        if ($montant === 0) {
            return null;
        }
        $client->increment('solde', $montant);

        return OperationCompte::create([
            'tenant_id' => $client->tenant_id, 'boutique_id' => $client->boutique_id, 'client_id' => $client->id,
            'vente_id' => $vente?->id, 'retour_id' => $extra['retour_id'] ?? null, 'type' => $type, 'montant' => $montant, 'solde_apres' => (int) $client->solde,
            'paiement_mode' => $extra['mode'] ?? null, 'reference' => $extra['reference'] ?? null,
            'motif' => $extra['motif'] ?? null, 'user_id' => $par?->id,
        ]);
    }

    /**
     * Le client paie une partie de ce qu'il doit. Sur une vente précise (`$vente`, ex. le solde d'une
     * réservation), sinon sur ses ventes à crédit les plus anciennes d'abord. Jamais plus que ce qu'il doit.
     */
    public function regler(Client $client, int $montant, string $mode, ?string $reference, ?Vente $vente, User $par): Client
    {
        if ($montant <= 0) {
            throw new RegleMetierException('Indiquez le montant réglé.');
        }
        if (! in_array($mode, self::MODES, true)) {
            throw new RegleMetierException('Moyen de paiement inconnu.');
        }
        if (in_array($mode, ['flooz', 'tmoney'], true) && trim((string) $reference) === '') {
            throw new RegleMetierException('La référence de la transaction est obligatoire pour le mobile money.');
        }

        return DB::transaction(function () use ($client, $montant, $mode, $reference, $vente, $par) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $ventes = Vente::where('client_id', $client->id)->where('statut', 'validee')->where('reste_du', '>', 0)
                ->when($vente, fn ($q) => $q->whereKey($vente->id))
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            $du = (int) $ventes->sum('reste_du');
            if ($du <= 0) {
                throw new RegleMetierException($vente ? 'Cette vente est déjà entièrement payée.' : 'Ce client ne doit rien.');
            }
            if ($montant > $du) {
                throw new RegleMetierException('Le montant dépasse ce qui reste dû (:du FCFA).', ['du' => number_format($du, 0, ',', ' ')]);
            }

            $this->imputer($ventes, $montant);
            $this->operation($client, 'reglement', $montant, $ventes->count() === 1 ? $ventes->first() : $vente, $par, [
                'mode' => $mode, 'reference' => $reference ? trim($reference) : null,
                'motif' => $ventes->count() === 1 ? 'Règlement '.$ventes->first()->numeroAffiche() : 'Règlement',
            ]);

            return $client->refresh();
        });
    }

    /** Ajout ou retrait manuel (administrateur) : reprise d'une ancienne dette, avoir rendu en espèces… */
    public function ajuster(Client $client, int $montant, string $motif, User $par): Client
    {
        if ($montant === 0 || trim($motif) === '') {
            throw new RegleMetierException('Indiquez un montant et un motif.');
        }

        return DB::transaction(function () use ($client, $montant, $motif, $par) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $this->operation($client, 'ajustement', $montant, null, $par, ['motif' => trim($motif)]);

            return $client->refresh();
        });
    }

    /** Diminue le reste dû des ventes données (dans l'ordre), pour un montant total ; renvoie ce qui n'a pu être imputé. */
    public function imputer(iterable $ventes, int $montant): int
    {
        foreach ($ventes as $v) {
            if ($montant <= 0) {
                break;
            }
            $part = min($montant, (int) $v->reste_du);
            if ($part > 0) {
                $v->decrement('reste_du', $part);
                $montant -= $part;
            }
        }

        return $montant;
    }
}
