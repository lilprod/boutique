<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Variante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Compte client : vente à crédit sous plafond, acompte, règlements, réservation, avoir et annulation. */
class CreditClientsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $vendeur;
    private Variante $variante;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $s = 'cr-'.Str::lower(Str::random(8));
        $plan = Plan::create(['nom' => $s, 'slug' => $s, 'prix' => 0, 'intervalle' => 'month', 'max_boutiques' => 1, 'max_utilisateurs' => 10, 'features' => [], 'actif' => true]);
        $tenant = Tenant::create(['nom' => $s, 'slug' => $s, 'statut' => 'active']);
        $boutique = $tenant->boutiques()->create(['nom' => $s, 'statut' => 'active']);
        $sub = $tenant->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'billing_provider' => 'cash']);
        $tenant->licenses()->create(['subscription_id' => $sub->id, 'status' => 'active', 'cle' => strtoupper($s), 'activated_at' => now(), 'expires_at' => now()->addMonth()]);
        $compte = fn (string $role) => User::factory()->create(['nom' => $role, 'email' => $role.'-'.$s, 'role' => $role, 'actif' => true, 'is_super_admin' => false, 'tenant_id' => $tenant->id, 'boutique_id' => $boutique->id]);
        $this->admin = $compte('boutique_admin');
        $this->vendeur = $compte('vendeur');
        $this->client = Client::create(['tenant_id' => $tenant->id, 'boutique_id' => $boutique->id, 'nom' => 'Ama']);

        Sanctum::actingAs($this->admin);
        $produit = $this->postJson('/api/produits', [
            'nom' => 'Wax Damier', 'type' => 'Wax', 'yards_par_pagne' => 6, 'vend_pagne' => true, 'vend_yard' => false,
            'prix_pagne' => 10000, 'prix_yard' => 0, 'prix_achat_pagne' => 6000,
            'variantes' => [['coloris' => 'Orange', 'c1' => '#E07A1F', 'c2' => '#23306B', 'seuil' => 1, 'stock' => 60]],
        ])->assertOk()->json();
        $this->variante = Variante::findOrFail($produit['variantes'][0]['id']);
    }

    /** Vente de `$pagnes` pagnes (10 000 chacun) au client, avec un règlement partiel. */
    private function vente(User $par, int $pagnes, array $reglement, array $extra = [])
    {
        Sanctum::actingAs($par);

        return $this->postJson('/api/ventes', $extra + [
            'client_id' => $this->client->id, 'remise_type' => 'pct', 'remise_valeur' => 0, 'paiement' => ['mode' => 'especes'],
            'lignes' => [['variante_id' => $this->variante->id, 'unite' => 'pagne', 'quantite' => $pagnes]],
            'reglement' => $reglement,
        ]);
    }

    private function solde(): int
    {
        return (int) $this->client->fresh()->solde;
    }

    public function test_un_vendeur_vend_a_credit_dans_la_limite_du_plafond(): void
    {
        // Plafond 0 par défaut : pas de crédit.
        $this->vente($this->vendeur, 2, ['paye' => 5000])->assertStatus(422);

        Sanctum::actingAs($this->admin);
        $this->putJson('/api/clients/'.$this->client->id.'/plafond', ['plafond_credit' => 20000])->assertOk();

        $v = $this->vente($this->vendeur, 2, ['paye' => 5000])->assertCreated()
            ->assertJsonPath('montant_paye', 5000)->assertJsonPath('credit_accorde', 15000)->assertJsonPath('reste_du', 15000)->assertJsonPath('total', 20000);
        $this->assertSame(-15000, $this->solde());
        // Les pagnes sont partis : vente à crédit, pas une réservation.
        $this->assertSame(48.0, (float) $this->variante->fresh()->stock);

        // 15 000 dus + 10 000 = 25 000 > 20 000 : refusé au vendeur, accordé par l'administrateur.
        $this->vente($this->vendeur, 1, ['paye' => 0])->assertStatus(422);
        $this->vente($this->admin, 1, ['paye' => 0])->assertCreated();
        $this->assertSame(-25000, $this->solde());

        Sanctum::actingAs($this->vendeur);
        $c = $this->getJson('/api/clients/'.$this->client->id.'/compte')->assertOk();
        $c->assertJsonPath('dette', 25000)->assertJsonPath('plafond_credit', 20000)->assertJsonCount(2, 'ventes_a_payer');
        $this->assertSame(['credit', 'credit'], collect($c->json('operations'))->pluck('type')->all());
        $this->assertSame([$this->client->id], collect($this->getJson('/api/clients?dette=1')->json('data'))->pluck('id')->all());
    }

    public function test_les_reglements_soldent_les_ventes_les_plus_anciennes_d_abord(): void
    {
        $premiere = $this->vente($this->admin, 1, ['paye' => 0])->assertCreated()->json('id');   // 10 000 dus
        $seconde = $this->vente($this->admin, 2, ['paye' => 5000])->assertCreated()->json('id'); // 15 000 dus

        Sanctum::actingAs($this->vendeur);
        $url = '/api/clients/'.$this->client->id.'/reglements';
        $this->postJson($url, ['montant' => 30000, 'mode' => 'especes'])->assertStatus(422);                 // plus que dû
        $this->postJson($url, ['montant' => 1000, 'mode' => 'flooz'])->assertStatus(422);                    // référence manquante
        $this->postJson($url, ['montant' => 12000, 'mode' => 'flooz', 'reference' => 'FZ-77'])->assertOk()->assertJsonPath('solde', -13000);

        $this->assertSame(0, \App\Models\Vente::find($premiere)->reste_du);
        $this->assertSame(13000, \App\Models\Vente::find($seconde)->reste_du);

        // Règlement ciblé sur une vente.
        $this->postJson($url, ['montant' => 13000, 'mode' => 'especes', 'vente_id' => $seconde])->assertOk()->assertJsonPath('solde', 0);
        $this->postJson($url, ['montant' => 1, 'mode' => 'especes'])->assertStatus(422);                     // ne doit plus rien
    }

    public function test_reservation_pagnes_mis_de_cote_puis_remis_une_fois_payes(): void
    {
        // Réservation : pas de plafond (les pagnes restent en boutique), stock mis de côté tout de suite.
        $v = $this->vente($this->vendeur, 2, ['paye' => 5000, 'reservation' => true])->assertCreated()->assertJsonPath('reservation', true)->json();
        $this->assertSame(48.0, (float) $this->variante->fresh()->stock);

        Sanctum::actingAs($this->vendeur);
        $this->postJson('/api/ventes/'.$v['id'].'/remettre')->assertStatus(422);  // pas encore payée
        $this->postJson('/api/clients/'.$this->client->id.'/reglements', ['montant' => 15000, 'mode' => 'especes', 'vente_id' => $v['id']])->assertOk();
        $this->postJson('/api/ventes/'.$v['id'].'/remettre')->assertOk();
        $this->assertNotNull(\App\Models\Vente::find($v['id'])->retiree_le);
        $this->postJson('/api/ventes/'.$v['id'].'/remettre')->assertStatus(422);  // déjà remis
    }

    public function test_reservation_abandonnee_annulee_l_acompte_reste_en_avoir_et_s_utilise(): void
    {
        $v = $this->vente($this->vendeur, 2, ['paye' => 5000, 'reservation' => true])->assertCreated()->json();
        $this->assertSame(-15000, $this->solde());

        // Le client renonce : l'administrateur annule, les pagnes reviennent, ses 5 000 lui restent en avoir.
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/ventes/'.$v['id'].'/annuler', ['motif' => 'Client a renoncé'])->assertOk();
        $this->assertSame(5000, $this->solde());
        $this->assertSame(60.0, (float) $this->variante->fresh()->stock);

        // L'avoir paie une partie d'un prochain achat.
        $this->vente($this->vendeur, 1, ['avoir' => 6000])->assertStatus(422);    // plus que l'avoir
        $this->vente($this->vendeur, 1, ['avoir' => 5000])->assertCreated()
            ->assertJsonPath('avoir_utilise', 5000)->assertJsonPath('montant_paye', 5000)->assertJsonPath('reste_du', 0);
        $this->assertSame(0, $this->solde());
    }

    public function test_sans_client_pas_de_credit_ni_d_avoir(): void
    {
        Sanctum::actingAs($this->admin);
        $base = ['remise_type' => 'pct', 'remise_valeur' => 0, 'paiement' => ['mode' => 'especes'], 'lignes' => [['variante_id' => $this->variante->id, 'unite' => 'pagne', 'quantite' => 1]]];
        $this->postJson('/api/ventes', $base + ['reglement' => ['paye' => 5000]])->assertStatus(422);
        $this->postJson('/api/ventes', $base + ['reglement' => ['avoir' => 1000]])->assertStatus(422);
        $this->postJson('/api/ventes', $base + ['reglement' => ['paye' => 20000]])->assertStatus(422);       // plus que le total
        $this->postJson('/api/ventes', $base)->assertCreated()->assertJsonPath('montant_paye', 10000)->assertJsonPath('reste_du', 0);
    }

    public function test_plafond_et_ajustement_reserves_a_l_administrateur(): void
    {
        Sanctum::actingAs($this->vendeur);
        $this->putJson('/api/clients/'.$this->client->id.'/plafond', ['plafond_credit' => 99999])->assertForbidden();
        $this->postJson('/api/clients/'.$this->client->id.'/compte', ['montant' => -5000, 'motif' => 'x'])->assertForbidden();

        // Reprise d'une ancienne dette tenue sur cahier.
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/clients/'.$this->client->id.'/compte', ['montant' => -8000, 'motif' => 'Reprise du cahier'])->assertOk()->assertJsonPath('solde', -8000);
        $this->postJson('/api/clients/'.$this->client->id.'/compte', ['montant' => -8000, 'motif' => ''])->assertStatus(422);
    }

    public function test_le_rapport_compte_l_argent_recu_et_les_dettes(): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/clients/'.$this->client->id.'/plafond', ['plafond_credit' => 50000])->assertOk();
        $this->vente($this->vendeur, 2, ['paye' => 5000])->assertCreated();                // 5 000 encaissés, 15 000 à crédit
        Sanctum::actingAs($this->vendeur);
        $this->postJson('/api/clients/'.$this->client->id.'/reglements', ['montant' => 4000, 'mode' => 'tmoney', 'reference' => 'TM-1'])->assertOk();

        Sanctum::actingAs($this->admin);
        $r = $this->getJson('/api/rapports/ventes')->assertOk();
        $r->assertJsonPath('totaux.ca', 20000)->assertJsonPath('totaux.credits', 15000)->assertJsonPath('totaux.reglements', 4000)->assertJsonPath('totaux.encours', 11000);
        $this->assertSame(['especes' => 5000, 'tmoney' => 4000], collect($r->json('par_paiement'))->pluck('montant', 'mode')->all());
    }
}
