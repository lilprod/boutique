<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Mouvement;
use App\Models\Parametre;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Variante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Retours partiels : remboursement ou avoir, dette réduite d'abord, stock et points, rapport net. */
class RetoursTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendeur;
    private Variante $variante;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $s = 'rt-'.Str::lower(Str::random(8));
        $plan = Plan::create(['nom' => $s, 'slug' => $s, 'prix' => 0, 'intervalle' => 'month', 'max_boutiques' => 1, 'max_utilisateurs' => 10, 'features' => [], 'actif' => true]);
        $tenant = Tenant::create(['nom' => $s, 'slug' => $s, 'statut' => 'active']);
        $boutique = $tenant->boutiques()->create(['nom' => $s, 'statut' => 'active']);
        $sub = $tenant->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'billing_provider' => 'cash']);
        $tenant->licenses()->create(['subscription_id' => $sub->id, 'status' => 'active', 'cle' => strtoupper($s), 'activated_at' => now(), 'expires_at' => now()->addMonth()]);
        $compte = fn (string $role) => User::factory()->create(['nom' => $role, 'email' => $role.'-'.$s, 'role' => $role, 'actif' => true, 'is_super_admin' => false, 'tenant_id' => $tenant->id, 'boutique_id' => $boutique->id]);
        $this->admin = $compte('boutique_admin');
        $this->vendeur = $compte('vendeur');
        $this->client = Client::create(['tenant_id' => $tenant->id, 'boutique_id' => $boutique->id, 'nom' => 'Ama']);
        Parametre::actuel($this->admin)->update(['unite_stock' => 'pagne', 'fidelite_active' => true, 'fidelite_tranche' => 1000]);

        Sanctum::actingAs($this->admin);
        $produit = $this->postJson('/api/produits', [
            'nom' => 'Wax Damier', 'type' => 'Wax', 'yards_par_pagne' => 6, 'vend_pagne' => true, 'vend_yard' => false,
            'prix_pagne' => 10000, 'prix_yard' => 0, 'prix_achat_pagne' => 6000,
            'variantes' => [['coloris' => 'Orange', 'c1' => '#E07A1F', 'c2' => '#23306B', 'seuil' => 1, 'stock' => 10]],
        ])->assertOk()->json();
        $this->variante = Variante::findOrFail($produit['variantes'][0]['id']);
    }

    /** Vente de 3 pagnes (30 000) au client, remise globale de 10 % (27 000) ; `$reglement` éventuel. */
    private function vente(array $reglement = []): array
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/ventes', [
            'client_id' => $this->client->id, 'remise_type' => 'pct', 'remise_valeur' => 10, 'paiement' => ['mode' => 'especes'],
            'lignes' => [['variante_id' => $this->variante->id, 'unite' => 'pagne', 'quantite' => 3]],
        ] + ($reglement ? ['reglement' => $reglement] : []))->assertCreated()->json();
    }

    private function retour(array $vente, float $quantite, string $dedommagement = 'remboursement', ?string $mode = 'especes')
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/ventes/'.$vente['id'].'/retours', [
            'lignes' => [['ligne_id' => $vente['lignes'][0]['id'], 'quantite' => $quantite]],
            'dedommagement' => $dedommagement, 'mode' => $mode, 'motif' => 'Défaut de teinture',
        ]);
    }

    public function test_retour_partiel_rembourse_au_prorata_du_net_encaisse_puis_le_reste(): void
    {
        $v = $this->vente();
        $this->assertSame(7.0, (float) $this->variante->fresh()->stock);

        // 1 pagne sur 3 : un tiers du net encaissé (27 000 → 9 000), remise comprise.
        $r = $this->retour($v, 1)->assertCreated();
        $r->assertJsonPath('retour.montant', 9000)->assertJsonPath('retour.montant_rembourse', 9000)->assertJsonPath('retour.paiement_mode', 'especes')
            ->assertJsonPath('vente.montant_retourne', 9000)->assertJsonPath('vente.lignes.0.quantite_retournee', 1);
        $this->assertSame(8.0, (float) $this->variante->fresh()->stock);
        $this->assertSame(1.0, (float) Mouvement::where('type', 'retour')->sum('quantite'));
        // Points : 27 gagnés, un tiers retiré.
        $this->assertSame(18, (int) $this->client->fresh()->points);

        // On ne rend jamais plus que vendu ; le dernier retour solde exactement la ligne.
        $this->retour($v, 2.5)->assertStatus(422);
        $this->retour($v, 2)->assertCreated()->assertJsonPath('retour.montant', 18000)->assertJsonPath('vente.montant_retourne', 27000);
        $this->assertSame(10.0, (float) $this->variante->fresh()->stock);
        $this->retour($v, 0.5)->assertStatus(422);
    }

    public function test_retour_en_avoir_credite_le_compte_du_client(): void
    {
        $v = $this->vente();
        $this->retour($v, 1, 'avoir', null)->assertCreated()->assertJsonPath('retour.montant_avoir', 9000);
        $this->assertSame(9000, (int) $this->client->fresh()->solde);

        // Sans client, pas d'avoir possible.
        Sanctum::actingAs($this->admin);
        $anonyme = $this->postJson('/api/ventes', ['remise_type' => 'pct', 'remise_valeur' => 0, 'paiement' => ['mode' => 'especes'],
            'lignes' => [['variante_id' => $this->variante->id, 'unite' => 'pagne', 'quantite' => 1]]])->json();
        $this->retour($anonyme, 1, 'avoir', null)->assertStatus(422);
        $this->retour($anonyme, 1, 'remboursement', null)->assertStatus(422); // moyen de remboursement manquant
    }

    public function test_sur_une_vente_a_credit_le_retour_reduit_d_abord_la_dette(): void
    {
        // 27 000 : 5 000 payés, 22 000 à crédit.
        $v = $this->vente(['paye' => 5000]);
        $this->assertSame(-22000, (int) $this->client->fresh()->solde);

        // Retour de 2 pagnes = 18 000 : tout sur la dette, rien à rembourser.
        $this->retour($v, 2)->assertCreated()->assertJsonPath('retour.dette_reduite', 18000)->assertJsonPath('retour.montant_rembourse', 0)
            ->assertJsonPath('vente.reste_du', 4000);
        $this->assertSame(-4000, (int) $this->client->fresh()->solde);

        // Dernier pagne = 9 000 : 4 000 effacent la dette, 5 000 remboursés.
        $this->retour($v, 1)->assertCreated()->assertJsonPath('retour.dette_reduite', 4000)->assertJsonPath('retour.montant_rembourse', 5000);
        $this->assertSame(0, (int) $this->client->fresh()->solde);
    }

    public function test_droits_et_annulation_apres_retour(): void
    {
        $v = $this->vente();
        Sanctum::actingAs($this->vendeur);
        $this->postJson('/api/ventes/'.$v['id'].'/retours', ['lignes' => [['ligne_id' => $v['lignes'][0]['id'], 'quantite' => 1]], 'dedommagement' => 'remboursement', 'mode' => 'especes', 'motif' => 'x'])
            ->assertForbidden();

        $this->retour($v, 1)->assertCreated();
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/ventes/'.$v['id'].'/annuler', ['motif' => 'Erreur'])->assertStatus(422);
        $this->getJson('/api/ventes/'.$v['id'])->assertOk()->assertJsonCount(1, 'retours')->assertJsonPath('retours.0.motif', 'Défaut de teinture');
    }

    public function test_le_rapport_deduit_les_retours(): void
    {
        $v = $this->vente();                       // 27 000, marge 27 000 − 18 000 = 9 000
        $this->retour($v, 1, 'remboursement', 'flooz')->assertCreated(); // 9 000 rendus, coût 6 000

        Sanctum::actingAs($this->admin);
        $r = $this->getJson('/api/rapports/ventes')->assertOk();
        $r->assertJsonPath('totaux.ca', 27000)->assertJsonPath('totaux.retours', 9000)->assertJsonPath('totaux.ca_net', 18000)
            ->assertJsonPath('totaux.marge_net', 6000);
        $this->assertSame(['especes' => 27000, 'flooz' => -9000], collect($r->json('par_paiement'))->pluck('montant', 'mode')->all());

        $csv = $this->get('/api/exports/retours.csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Défaut de teinture', $csv);
    }
}
