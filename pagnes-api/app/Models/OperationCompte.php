<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Une variation du solde d'un client (voir CompteClientService, seul à en créer). */
class OperationCompte extends Model
{
    use TenantScoped;

    protected $table = 'operations_compte';

    protected $fillable = ['tenant_id', 'boutique_id', 'client_id', 'vente_id', 'retour_id', 'type', 'montant', 'solde_apres', 'paiement_mode', 'reference', 'motif', 'user_id'];

    protected function casts(): array
    {
        return ['montant' => 'integer', 'solde_apres' => 'integer'];
    }

    public function vente(): BelongsTo
    {
        return $this->belongsTo(Vente::class);
    }

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
