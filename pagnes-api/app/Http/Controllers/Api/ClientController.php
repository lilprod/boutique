<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\RegleMetierException;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Vente;
use App\Services\CompteClientService;
use App\Services\FideliteService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class ClientController extends Controller
{
    /**
     * Clients de la boutique, paginés (100 par défaut, 200 au plus), triés par nom.
     * `?q=` : recherche dans le nom, le téléphone (chiffres seuls, espaces ignorés) et l'adresse.
     * C'est cette recherche que la caisse et la page Clients interrogent à chaque frappe.
     */
    public function index(Request $request)
    {
        $filtres = $request->validate(['q' => 'nullable|string|max:100', 'dette' => 'nullable|boolean']);

        return $this->avecStatistiques(Client::query()->forCurrentContext($request->user()))
            ->when(trim($filtres['q'] ?? '') !== '', fn (Builder $q) => $this->recherche($q, trim($filtres['q'])))
            ->when(! empty($filtres['dette']), fn (Builder $q) => $q->where('solde', '<', 0)) // « qui me doit ? »
            ->orderBy('nom')->orderBy('id')
            ->paginate(max(1, min(200, $request->integer('per_page', 100))))
            ->through(fn (Client $c) => $this->formater($c));
    }

    /** Une fiche, avec les mêmes statistiques que la liste (solde de points à jour compris). */
    public function show(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);

        return $this->formater($this->avecStatistiques(Client::query())->findOrFail($client->id));
    }

    /** withCount/withSum/withMax : achats, dépense et dernier achat (ventes validées) sans requête par client. */
    private function avecStatistiques(Builder $q): Builder
    {
        $validees = fn ($v) => $v->where('statut', 'validee');

        return $q->withCount(['ventes as achats' => $validees])
            ->withSum(['ventes as depense' => $validees], 'total')
            ->withMax(['ventes as derniere_vente' => $validees], 'created_at');
    }

    private function recherche(Builder $q, string $mot): void
    {
        $like = '%'.addcslashes($mot, '%_\\').'%';
        $chiffres = preg_replace('/\D+/', '', $mot);
        $q->where(function (Builder $w) use ($like, $chiffres) {
            $w->where('nom', 'like', $like)->orWhere('adresse', 'like', $like)->orWhere('telephone', 'like', $like);
            // « 90 12 34 » retrouve « +228 90123456 » : on compare aussi les chiffres seuls.
            if (strlen($chiffres) >= 3) {
                $w->orWhereRaw("REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '.', '') LIKE ?", ['%'.$chiffres.'%']);
            }
        });
    }

    private function formater(Client $c): Client
    {
        $c->depense = (int) $c->depense;
        $c->derniere_vente = $c->derniere_vente ? Carbon::parse($c->derniere_vente)->toIso8601String() : null;

        return $c;
    }

    public function store(Request $request)
    {
        $data = $request->validate(['nom' => 'required|string|max:190', 'telephone' => 'nullable|string|max:40', 'adresse' => 'nullable|string|max:190']);

        return response()->json(Client::create(array_merge($data, [
            'tenant_id' => $request->user()->tenant_id,
            'boutique_id' => $request->user()->boutique_id,
        ])), 201);
    }

    public function update(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);

        $data = $request->validate(['nom' => 'required|string|max:190', 'telephone' => 'nullable|string|max:40', 'adresse' => 'nullable|string|max:190']);
        $client->update(array_merge($data, [
            'tenant_id' => $request->user()->tenant_id,
            'boutique_id' => $request->user()->boutique_id,
        ]));

        return response()->json($client);
    }

    /** Compte du client : solde (avoir ou dette), plafond, ventes qui restent à payer et dernières opérations. */
    public function compte(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);

        return [
            'solde' => (int) $client->solde, 'dette' => $client->dette(), 'avoir' => max(0, (int) $client->solde),
            'plafond_credit' => (int) $client->plafond_credit,
            'ventes_a_payer' => Vente::where('client_id', $client->id)->where('statut', 'validee')->where('reste_du', '>', 0)
                ->orderBy('created_at')->get(['id', 'numero', 'created_at', 'total', 'reste_du', 'reservation', 'retiree_le']),
            'operations' => $client->operationsCompte()->with('utilisateur:id,nom', 'vente:id,numero')->latest()->latest('id')->limit(200)->get(),
        ];
    }

    /** Règlement d'une dette ou du solde d'une réservation (vendeur ou administrateur). */
    public function regler(Request $request, Client $client, CompteClientService $compte)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);
        $data = $request->validate([
            'montant' => 'required|integer|min:1|max:1000000000',
            'mode' => 'required|in:especes,flooz,tmoney,carte',
            'reference' => 'nullable|string|max:100',
            'vente_id' => 'nullable|integer',
        ]);
        $vente = null;
        if (! empty($data['vente_id'])) {
            $vente = Vente::query()->forCurrentContext($request->user())->where('client_id', $client->id)->whereKey($data['vente_id'])->first();
            abort_unless($vente, 404);
        }
        try {
            return response()->json($compte->regler($client, (int) $data['montant'], $data['mode'], $data['reference'] ?? null, $vente, $request->user()));
        } catch (RegleMetierException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Plafond de crédit du client (administrateur) : dette maximale qu'un vendeur peut lui accorder. */
    public function plafond(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);
        $data = $request->validate(['plafond_credit' => 'required|integer|min:0|max:1000000000']);
        $client->forceFill(['plafond_credit' => $data['plafond_credit']])->save();

        return response()->json($client);
    }

    /** Ajout ou retrait manuel sur le compte (administrateur), toujours avec un motif. */
    public function ajusterCompte(Request $request, Client $client, CompteClientService $compte)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);
        $data = $request->validate(['montant' => 'required|integer|between:-1000000000,1000000000', 'motif' => 'required|string|max:190']);
        try {
            return response()->json($compte->ajuster($client, (int) $data['montant'], $data['motif'], $request->user()));
        } catch (RegleMetierException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Historique des points de fidélité du client, le plus récent d'abord. */
    public function points(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);

        return [
            'solde' => $client->points,
            'mouvements' => $client->mouvementsPoints()->with('utilisateur:id,nom', 'vente:id,numero')
                ->latest()->latest('id')->limit(200)->get(),
        ];
    }

    /** Ajout ou retrait manuel de points (administrateur), toujours avec un motif. */
    public function ajusterPoints(Request $request, Client $client, FideliteService $fidelite)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);
        $data = $request->validate(['points' => 'required|integer|between:-100000000,100000000', 'motif' => 'required|string|max:190']);
        try {
            return response()->json($fidelite->ajuster($client, (int) $data['points'], $data['motif'], $request->user()));
        } catch (RegleMetierException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, Client $client)
    {
        abort_unless($client->belongsToCurrentContext($request->user()), 404);

        $client->delete(); // ventes.client_id passe à NULL (nullOnDelete) : l'historique reste.

        return response()->noContent();
    }
}
