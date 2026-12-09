<?php

namespace Tests\Feature;

use App\Models\Mouvement;
use App\Models\Parametre;
use App\Models\Plan;
use App\Models\PrixProduit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Variante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Fournisseurs et bons de commande : brouillon, envoi, réceptions partielles, stock et prix d'achat. */
class FournisseursTest extends TestCase
{
    use RefreshDatabase;

    private function boutique(): array
    {
        $s = 'fo-'.Str::lower(Str::random(8));
        $plan = Plan::create(['nom' => $s, 'slug' => $s, 'prix' => 0, 'intervalle' => 'month', 'max_boutiques' => 1, 'max_utilisateurs' => 10, 'features' => [], 'actif' => true]);
        $tenant = Tenant::create(['nom' => $s, 'slug' => $s, 'statut' => 'active']);
        $boutique = $tenant->boutiques()->create(['nom' => $s, 'statut' => 'active']);
        $sub = $tenant->subscriptions()->create(['plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(), 'billing_provider' => 'cash']);
        $tenant->licenses()->create(['subscription_id' => $sub->id, 'status' => 'active', 'cle' => strtoupper($s), 'activated_at' => now(), 'expires_at' => now()->addMonth()]);
        $compte = fn (string $role) => User::factory()->create(['nom' => $role, 'email' => $role.'-'.$s, 'role' => $role, 'actif' => true, 'is_super_admin' => false, 'tenant_id' => $tenant->id, 'boutique_id' => $boutique->id]);
        $admin = $compte('boutique_admin');
        $vendeur = $compte('vendeur');
        Parametre::actuel($admin)->update(['unite_stock' => 'pagne']);

        Sanctum::actingAs($admin);
        $produit = $this->postJson('/api/produits', [
            'nom' => 'Wax Damier', 'type' => 'Wax', 'yards_par_pagne' => 6, 'vend_pagne' => true, 'vend_yard' => false,
            'prix_pagne' => 10000, 'prix_yard' => 0, 'prix_achat_pagne' => 6000,
            'variantes' => [
                ['coloris' => 'Orange', 'c1' => '#E07A1F', 'c2' => '#23306B', 'seuil' => 1, 'stock' => 2],
                ['coloris' => 'Vert', 'c1' => '#1F8A5B', 'c2' => '#F2C230', 'seuil' => 1, 'stock' => 0],
            ],
        ])->assertOk()->json();

        return ['admin' => $admin, 'vendeur' => $vendeur, 'orange' => Variante::findOrFail($produit['variantes'][0]['id']), 'vert' => Variante::findOrFail($produit['variantes'][1]['id'])];
    }

    private function fournisseur(): int
    {
        return $this->postJson('/api/fournisseurs-fiches', ['nom' => 'Vlisco Lomé', 'telephone' => '+228 22 00 00 00'])->assertCreated()->json('id');
    }

    public function test_cycle_complet_d_un_bon_de_commande(): void
    {
        $b = $this->boutique();
        $f = $this->fournisseur();

        // Brouillon : 10 Orange et 5 Vert, au nouveau prix d'achat de 6 500.
        $bon = $this->postJson('/api/bons-commande', ['fournisseur_id' => $f, 'date_prevue' => now()->addWeek()->toDateString(), 'lignes' => [
            ['variante_id' => $b['orange']->id, 'unite' => 'pagne', 'quantite' => 10, 'prix_achat_pagne' => 6500],
            ['variante_id' => $b['vert']->id, 'unite' => 'pagne', 'quantite' => 5, 'prix_achat_pagne' => 6500],
        ]])->assertCreated()->assertJsonPath('numero_affiche', 'BC-00001')->assertJsonPath('statut', 'brouillon')
            ->assertJsonPath('lignes.0.montant', 65000)->json();

        // Modifiable tant qu'il est en brouillon, puis envoyé.
        $this->putJson('/api/bons-commande/'.$bon['id'], ['fournisseur_id' => $f, 'lignes' => [
            ['variante_id' => $b['orange']->id, 'unite' => 'pagne', 'quantite' => 8, 'prix_achat_pagne' => 6500],
            ['variante_id' => $b['vert']->id, 'unite' => 'pagne', 'quantite' => 5, 'prix_achat_pagne' => 6500],
        ]])->assertOk();
        $bon = $this->postJson('/api/bons-commande/'.$bon['id'].'/envoyer')->assertOk()->assertJsonPath('statut', 'envoye')->json();
        $this->putJson('/api/bons-commande/'.$bon['id'], ['fournisseur_id' => $f, 'lignes' => [['variante_id' => $b['orange']->id, 'unite' => 'pagne', 'quantite' => 1]]])->assertStatus(422);

        // Première livraison : 5 Orange. Stock, mouvement « réception » lié au fournisseur et au bon, prix d'achat à jour.
        [$orange, $vert] = [$bon['lignes'][0]['id'], $bon['lignes'][1]['id']];
        $this->postJson('/api/bons-commande/'.$bon['id'].'/receptions', ['lignes' => [['ligne_id' => $orange, 'quantite' => 5]]])
            ->assertOk()->assertJsonPath('statut', 'partiel')->assertJsonPath('lignes.0.quantite_recue', 5);
        $this->assertSame(7.0, (float) $b['orange']->fresh()->stock);
        $m = Mouvement::where('type', 'reception')->firstOrFail();
        $this->assertSame([$f, $bon['id'], 'Vlisco Lomé', 6500], [$m->fournisseur_id, $m->bon_commande_id, $m->fournisseur, $m->prix_achat_pagne]);
        $this->assertSame(6500, (int) $b['orange']->produit->fresh()->prix_achat_pagne);
        $this->assertSame(6500, PrixProduit::where('produit_id', $b['orange']->produit_id)->latest('id')->value('prix_achat_pagne'));

        // Pas plus que commandé ; la seconde livraison complète le bon.
        $this->postJson('/api/bons-commande/'.$bon['id'].'/receptions', ['lignes' => [['ligne_id' => $orange, 'quantite' => 4]]])->assertStatus(422);
        $this->postJson('/api/bons-commande/'.$bon['id'].'/receptions', ['lignes' => [['ligne_id' => $orange, 'quantite' => 3], ['ligne_id' => $vert, 'quantite' => 5]]])
            ->assertOk()->assertJsonPath('statut', 'recu');
        $this->assertSame([10.0, 5.0], [(float) $b['orange']->fresh()->stock, (float) $b['vert']->fresh()->stock]);
        $this->postJson('/api/bons-commande/'.$bon['id'].'/receptions', ['lignes' => [['ligne_id' => $vert, 'quantite' => 1]]])->assertStatus(422);

        // Les mouvements « réception » se filtrent et s'exportent.
        $this->assertCount(3, $this->getJson('/api/mouvements?type=reception')->assertOk()->json('data'));
    }

    public function test_cloturer_un_bon_partiel_et_annuler_un_bon_sans_reception(): void
    {
        $b = $this->boutique();
        $f = $this->fournisseur();
        $ligne = fn () => ['fournisseur_id' => $f, 'lignes' => [['variante_id' => $b['orange']->id, 'unite' => 'pagne', 'quantite' => 10]]];

        $partiel = $this->postJson('/api/bons-commande', $ligne())->assertCreated()->json();
        $this->postJson('/api/bons-commande/'.$partiel['id'].'/receptions', ['lignes' => [['ligne_id' => $partiel['lignes'][0]['id'], 'quantite' => 4]]])->assertOk();
        $this->postJson('/api/bons-commande/'.$partiel['id'].'/fermer')->assertOk()->assertJsonPath('statut', 'recu'); // clôturé

        $vide = $this->postJson('/api/bons-commande', $ligne())->assertCreated()->assertJsonPath('numero_affiche', 'BC-00002')->json();
        $this->postJson('/api/bons-commande/'.$vide['id'].'/fermer')->assertOk()->assertJsonPath('statut', 'annule');
        $this->postJson('/api/bons-commande/'.$vide['id'].'/fermer')->assertStatus(422);

        $this->assertCount(0, $this->getJson('/api/bons-commande?statut=en_cours')->json('data'));
        // Un fournisseur qui a des bons ne se supprime pas : il se désactive.
        $this->deleteJson('/api/fournisseurs-fiches/'.$f)->assertStatus(422);
        $this->putJson('/api/fournisseurs-fiches/'.$f, ['nom' => 'Vlisco Lomé', 'actif' => false])->assertOk()->assertJsonPath('actif', false);
    }

    public function test_droits_et_isolation(): void
    {
        $b = $this->boutique();
        $f = $this->fournisseur();
        $autre = $this->boutique();

        // Un fournisseur ou un article d'une autre boutique est refusé.
        Sanctum::actingAs($autre['admin']);
        $this->postJson('/api/bons-commande', ['fournisseur_id' => $f, 'lignes' => [['variante_id' => $autre['orange']->id, 'unite' => 'pagne', 'quantite' => 1]]])->assertStatus(422);
        $this->putJson('/api/fournisseurs-fiches/'.$f, ['nom' => 'Pirate'])->assertNotFound();
        $propre = $this->postJson('/api/fournisseurs-fiches', ['nom' => 'Uniwax'])->json('id');
        $this->postJson('/api/bons-commande', ['fournisseur_id' => $propre, 'lignes' => [['variante_id' => $b['orange']->id, 'unite' => 'pagne', 'quantite' => 1]]])->assertStatus(422);

        Sanctum::actingAs($b['vendeur']);
        $this->getJson('/api/bons-commande')->assertForbidden();
        $this->getJson('/api/fournisseurs-fiches')->assertForbidden();

        // Les fiches alimentent les suggestions du formulaire d'entrée de stock.
        Sanctum::actingAs($b['admin']);
        $this->assertContains('Vlisco Lomé', $this->getJson('/api/fournisseurs')->json());
    }
}
