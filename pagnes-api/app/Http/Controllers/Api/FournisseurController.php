<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RegleMetierException;
use App\Http\Controllers\Controller;
use App\Models\BonCommande;
use App\Models\Fournisseur;
use App\Models\Mouvement;
use App\Services\BonCommandeService;
use App\Services\StockService;
use Illuminate\Http\Request;

/** Fournisseurs et bons de commande de la boutique (administrateur). */
class FournisseurController extends Controller
{
    public function __construct(private BonCommandeService $bons) {}

    /* ---------- Fournisseurs ---------- */

    public function index(Request $request)
    {
        return Fournisseur::query()->forCurrentContext($request->user())
            ->withCount(['bons as bons_en_cours' => fn ($q) => $q->whereIn('statut', ['brouillon', 'envoye', 'partiel'])])
            ->orderByDesc('actif')->orderBy('nom')->get();
    }

    public function store(Request $request)
    {
        $user = $request->user();

        return response()->json(Fournisseur::create($this->valider($request) + ['tenant_id' => $user->tenant_id, 'boutique_id' => $user->boutique_id]), 201);
    }

    public function update(Request $request, Fournisseur $fournisseur)
    {
        abort_unless($fournisseur->belongsToCurrentContext($request->user()), 404);
        $fournisseur->update($this->valider($request));

        return $fournisseur->fresh();
    }

    /** Supprimé seulement s'il n'a ni bon ni entrée de stock ; sinon, le désactiver garde l'historique. */
    public function destroy(Request $request, Fournisseur $fournisseur)
    {
        abort_unless($fournisseur->belongsToCurrentContext($request->user()), 404);
        if ($fournisseur->bons()->exists() || Mouvement::where('fournisseur_id', $fournisseur->id)->exists()) {
            return response()->json(['message' => __('Ce fournisseur a un historique (bons, réceptions) : désactivez-le plutôt.')], 422);
        }
        $fournisseur->delete();

        return response()->noContent();
    }

    private function valider(Request $request): array
    {
        return $request->validate([
            'nom' => 'required|string|max:150',
            'telephone' => 'nullable|string|max:40',
            'adresse' => 'nullable|string|max:190',
            'notes' => 'nullable|string|max:500',
            'actif' => 'sometimes|boolean',
        ], ['nom.required' => __('Le nom du fournisseur est obligatoire.')]);
    }

    /* ---------- Bons de commande ---------- */

    public function bons(Request $request)
    {
        $f = $request->validate(['statut' => 'nullable|in:brouillon,envoye,partiel,recu,annule,en_cours', 'fournisseur_id' => 'nullable|integer']);

        return BonCommande::query()->forCurrentContext($request->user())
            ->with('fournisseur:id,nom', 'lignes.variante:id,produit_id,coloris', 'lignes.variante.produit:id,nom,yards_par_pagne')
            ->when(($f['statut'] ?? null) === 'en_cours', fn ($q) => $q->whereIn('statut', ['brouillon', 'envoye', 'partiel']))
            ->when(! empty($f['statut']) && $f['statut'] !== 'en_cours', fn ($q) => $q->where('statut', $f['statut']))
            ->when(! empty($f['fournisseur_id']), fn ($q) => $q->where('fournisseur_id', $f['fournisseur_id']))
            ->latest()->latest('id')
            ->paginate(max(1, min(200, $request->integer('per_page', 50))));
    }

    public function bon(Request $request, BonCommande $bon)
    {
        abort_unless($bon->belongsToCurrentContext($request->user()), 404);

        return $this->bons->charger($bon);
    }

    public function storeBon(Request $request)
    {
        return $this->repondre(fn () => $this->bons->enregistrer(null, ...$this->validerBon($request)), 201);
    }

    public function updateBon(Request $request, BonCommande $bon)
    {
        abort_unless($bon->belongsToCurrentContext($request->user()), 404);

        return $this->repondre(fn () => $this->bons->enregistrer($bon, ...$this->validerBon($request)));
    }

    public function envoyer(Request $request, BonCommande $bon)
    {
        abort_unless($bon->belongsToCurrentContext($request->user()), 404);

        return $this->repondre(fn () => $this->bons->envoyer($bon));
    }

    public function recevoir(Request $request, BonCommande $bon, StockService $stock)
    {
        abort_unless($bon->belongsToCurrentContext($request->user()), 404);
        $data = $request->validate(['lignes' => 'required|array|min:1', 'lignes.*.ligne_id' => 'required|integer', 'lignes.*.quantite' => 'required|numeric|min:0']);

        return $this->repondre(fn () => $this->bons->recevoir($bon, $data['lignes'], $request->user(), $stock));
    }

    public function fermer(Request $request, BonCommande $bon)
    {
        abort_unless($bon->belongsToCurrentContext($request->user()), 404);

        return $this->repondre(fn () => $this->bons->fermer($bon));
    }

    private function validerBon(Request $request): array
    {
        $data = $request->validate([
            'fournisseur_id' => 'required|integer',
            'date_prevue' => 'nullable|date',
            'notes' => 'nullable|string|max:500',
            'lignes' => 'required|array|min:1|max:200',
            'lignes.*.variante_id' => 'required|integer',
            'lignes.*.unite' => 'required|in:pagne,yard,metre',
            'lignes.*.quantite' => 'required|numeric|min:0.01',
            'lignes.*.prix_achat_pagne' => 'nullable|integer|min:0',
        ]);

        return [$data, $data['lignes'], $request->user()];
    }

    private function repondre(callable $fn, int $statut = 200)
    {
        try {
            return response()->json($fn(), $statut);
        } catch (RegleMetierException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
