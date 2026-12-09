<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    use TenantScoped;

    // `points` et `solde` ne sont pas modifiables en masse : seuls FideliteService et CompteClientService
    // les font varier (avec trace). Le plafond de crédit se fixe par une route réservée à l'administrateur.
    protected $fillable = ['tenant_id', 'boutique_id', 'nom', 'telephone', 'adresse'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'solde' => 'integer', 'plafond_credit' => 'integer'];
    }

    public function operationsCompte(): HasMany
    {
        return $this->hasMany(OperationCompte::class);
    }

    /** Ce que le client doit (0 s'il a un avoir). */
    public function dette(): int
    {
        return max(0, -(int) $this->solde);
    }

    public function mouvementsPoints(): HasMany
    {
        return $this->hasMany(MouvementPoints::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function boutique(): BelongsTo
    {
        return $this->belongsTo(Boutique::class);
    }

    public function ventes(): HasMany
    {
        return $this->hasMany(Vente::class);
    }
}
