<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BonCommandeLigne extends Model
{
    protected $table = 'bon_commande_lignes';

    protected $fillable = ['bon_commande_id', 'variante_id', 'unite', 'quantite', 'quantite_recue', 'prix_achat_pagne'];

    protected $appends = ['montant'];

    protected function casts(): array
    {
        return ['quantite' => 'float', 'quantite_recue' => 'float', 'prix_achat_pagne' => 'integer'];
    }

    public function variante(): BelongsTo
    {
        return $this->belongsTo(Variante::class);
    }

    /** Montant prévu de la ligne au prix d'achat du pagne (0 si pas de prix). */
    public function getMontantAttribute(): int
    {
        $p = $this->variante?->produit;
        if (! $p || ! $this->prix_achat_pagne || (float) $p->yards_par_pagne <= 0) {
            return 0;
        }

        return (int) round($p->yardsPour($this->unite, (float) $this->quantite) * $this->prix_achat_pagne / (float) $p->yards_par_pagne);
    }
}
