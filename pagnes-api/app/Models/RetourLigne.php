<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetourLigne extends Model
{
    protected $fillable = ['retour_id', 'ligne_vente_id', 'quantite', 'quantite_stock', 'montant', 'cout'];

    protected function casts(): array
    {
        return ['quantite' => 'float', 'quantite_stock' => 'float', 'montant' => 'integer', 'cout' => 'integer'];
    }

    public function ligneVente(): BelongsTo
    {
        return $this->belongsTo(LigneVente::class);
    }
}
