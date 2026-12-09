<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Retour partiel d'articles d'une vente (voir RetourService, seul à en créer). */
class Retour extends Model
{
    use TenantScoped;

    protected $fillable = ['tenant_id', 'boutique_id', 'vente_id', 'montant', 'dette_reduite', 'montant_rembourse', 'montant_avoir', 'paiement_mode', 'cout', 'points_retires', 'motif', 'user_id'];

    protected function casts(): array
    {
        return ['montant' => 'integer', 'dette_reduite' => 'integer', 'montant_rembourse' => 'integer', 'montant_avoir' => 'integer', 'cout' => 'integer', 'points_retires' => 'integer'];
    }

    public function vente(): BelongsTo
    {
        return $this->belongsTo(Vente::class);
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(RetourLigne::class);
    }

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
