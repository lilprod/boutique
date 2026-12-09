<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bon de commande à un fournisseur (voir BonCommandeService). */
class BonCommande extends Model
{
    use TenantScoped;

    protected $table = 'bons_commande';

    protected $fillable = ['tenant_id', 'boutique_id', 'numero', 'fournisseur_id', 'statut', 'date_prevue', 'notes', 'user_id', 'envoye_le', 'recu_le'];

    protected $appends = ['numero_affiche'];

    protected function casts(): array
    {
        return ['date_prevue' => 'date:Y-m-d', 'envoye_le' => 'datetime', 'recu_le' => 'datetime'];
    }

    public function getNumeroAfficheAttribute(): string
    {
        return 'BC-'.str_pad((string) $this->numero, 5, '0', STR_PAD_LEFT);
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(BonCommandeLigne::class);
    }

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
