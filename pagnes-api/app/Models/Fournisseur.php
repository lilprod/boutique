<?php

namespace App\Models;

use App\Models\Concerns\TenantScoped;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Fournisseur extends Model
{
    use TenantScoped;

    protected $fillable = ['tenant_id', 'boutique_id', 'nom', 'telephone', 'adresse', 'notes', 'actif'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }

    public function bons(): HasMany
    {
        return $this->hasMany(BonCommande::class);
    }
}
