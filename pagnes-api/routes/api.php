<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\FournisseurController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ParametreController;
use App\Http\Controllers\Api\ProduitController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\RapportController;
use App\Http\Controllers\Api\ProprietaireController;
use App\Http\Controllers\Api\StatistiqueController;
use App\Http\Controllers\Api\SuperAdminController;
use App\Http\Controllers\Api\TenantPortalController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VarianteController;
use App\Http\Controllers\Api\VenteController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// choisir_boutique : le gérant travaille dans la boutique indiquée par l'en-tête X-Boutique (voir ChoisirBoutique).
Route::middleware(['auth:sanctum', 'actif', 'choisir_boutique'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Espace entreprise : gérant uniquement (paiements, factures, clé de licence).
    Route::middleware(['tenant_admin', 'tenant_active'])->prefix('tenant')->group(function () {
        Route::get('/plans', [TenantPortalController::class, 'plans']);
        Route::get('/dashboard', [TenantPortalController::class, 'dashboard']);
        Route::get('/notifications', [TenantPortalController::class, 'notifications']);
        Route::get('/boutiques', [TenantPortalController::class, 'boutiques']);
        Route::post('/boutiques', [TenantPortalController::class, 'storeBoutique']);
        Route::put('/boutiques/{boutiqueId}', [TenantPortalController::class, 'updateBoutique'])->whereNumber('boutiqueId');
        Route::post('/boutiques/{boutiqueId}/fermer', [TenantPortalController::class, 'fermerBoutique'])->whereNumber('boutiqueId');
        Route::post('/boutiques/{boutiqueId}/rouvrir', [TenantPortalController::class, 'rouvrirBoutique'])->whereNumber('boutiqueId');
        Route::get('/subscription', [TenantPortalController::class, 'subscription']);
        Route::get('/payments', [TenantPortalController::class, 'payments']);
        Route::get('/payments/{paymentId}/invoice', [TenantPortalController::class, 'invoice']);
        Route::get('/payments/{paymentId}/attachment', [TenantPortalController::class, 'attachment']);
        // Lecture seule : le renouvellement et le paiement se font côté super admin.
    });

    Route::middleware('super_admin')->prefix('super-admin')->group(function () {
        Route::get('/dashboard', [SuperAdminController::class, 'dashboard']);
        Route::get('/notifications', [SuperAdminController::class, 'notifications']);
        Route::get('/tenants', [SuperAdminController::class, 'index']);
        Route::get('/payments', [SuperAdminController::class, 'payments']);
        Route::get('/payments/export.csv', [SuperAdminController::class, 'exportPayments']);
        Route::get('/payments/{payment}/invoice', [SuperAdminController::class, 'invoice']);
        Route::get('/payments/{payment}/attachment', [SuperAdminController::class, 'attachment']);
        Route::post('/tenants', [SuperAdminController::class, 'storeTenant']);
        Route::post('/tenants/{tenant}/payments', [SuperAdminController::class, 'storePayment']);
        Route::post('/tenants/{tenant}/renouvellements', [SuperAdminController::class, 'renouveler']);
        Route::get('/plans', [SuperAdminController::class, 'plans']);
        Route::post('/plans', [SuperAdminController::class, 'storePlan']);
        Route::get('/tenants/{tenant}/subscription', [SuperAdminController::class, 'tenantSubscription']);
        Route::post('/tenants/{tenant}/subscribe', [SuperAdminController::class, 'subscribeTenant']);
        Route::put('/tenants/{tenant}/subscription-status', [SuperAdminController::class, 'updateSubscriptionStatus']);
    });

    Route::middleware(['boutique_context', 'tenant_active'])->group(function () {
        // Lecture ouverte aux vendeurs (caisse, consultation du stock).
        Route::get('produits', [ProduitController::class, 'index']);
        Route::get('mouvements', [VarianteController::class, 'mouvements']);
        Route::get('parametres', [ParametreController::class, 'show']);
        Route::get('proprietaires', [ProprietaireController::class, 'index']);
        Route::get('promotions', [PromotionController::class, 'index']);
        Route::get('notifications', [NotificationController::class, 'boutique']);

        Route::get('clients', [ClientController::class, 'index']);
        Route::post('clients', [ClientController::class, 'store']);
        Route::put('clients/{client}', [ClientController::class, 'update']);
        Route::get('clients/{client}', [ClientController::class, 'show']);
        Route::get('clients/{client}/points', [ClientController::class, 'points']);
        Route::get('clients/{client}/compte', [ClientController::class, 'compte']);
        Route::post('clients/{client}/reglements', [ClientController::class, 'regler']);
        Route::post('ventes/{vente}/remettre', [VenteController::class, 'remettre']);

        Route::get('tableau-de-bord', [StatistiqueController::class, 'tableauDeBord']);

        Route::get('ventes', [VenteController::class, 'index']);
        Route::get('ventes/{vente}', [VenteController::class, 'show']);
        Route::post('ventes', [VenteController::class, 'store']);

        // Réservé à l'administrateur de cette boutique.
        Route::middleware('admin')->group(function () {
            Route::post('produits', [ProduitController::class, 'store']);
            Route::put('produits/{produit}', [ProduitController::class, 'update']);
            Route::delete('produits/{produit}', [ProduitController::class, 'destroy']);
            Route::post('produits/{produit}/image', [ProduitController::class, 'image']);
            Route::delete('produits/{produit}/image', [ProduitController::class, 'supprimerImage']);
            Route::get('produits/{produit}/prix', [ProduitController::class, 'prix']);

            Route::get('fournisseurs', [StatistiqueController::class, 'fournisseurs']); // noms déjà saisis (suggestions)
            // Fournisseurs (fiches) et bons de commande.
            Route::get('fournisseurs-fiches', [FournisseurController::class, 'index']);
            Route::post('fournisseurs-fiches', [FournisseurController::class, 'store']);
            Route::put('fournisseurs-fiches/{fournisseur}', [FournisseurController::class, 'update']);
            Route::delete('fournisseurs-fiches/{fournisseur}', [FournisseurController::class, 'destroy']);
            Route::get('bons-commande', [FournisseurController::class, 'bons']);
            Route::post('bons-commande', [FournisseurController::class, 'storeBon']);
            Route::get('bons-commande/{bon}', [FournisseurController::class, 'bon']);
            Route::put('bons-commande/{bon}', [FournisseurController::class, 'updateBon']);
            Route::post('bons-commande/{bon}/envoyer', [FournisseurController::class, 'envoyer']);
            Route::post('bons-commande/{bon}/receptions', [FournisseurController::class, 'recevoir']);
            Route::post('bons-commande/{bon}/fermer', [FournisseurController::class, 'fermer']);
            Route::post('variantes/{variante}/entree', [VarianteController::class, 'entree']);
            Route::post('variantes/{variante}/ajuster', [VarianteController::class, 'ajuster']);

            Route::delete('clients/{client}', [ClientController::class, 'destroy']);
            Route::post('clients/{client}/points', [ClientController::class, 'ajusterPoints']);
            Route::put('clients/{client}/plafond', [ClientController::class, 'plafond']);
            Route::post('clients/{client}/compte', [ClientController::class, 'ajusterCompte']);
            Route::post('ventes/{vente}/annuler', [VenteController::class, 'annuler']);
            Route::post('ventes/{vente}/retours', [VenteController::class, 'retour']);

            Route::put('parametres', [ParametreController::class, 'update']);
            Route::apiResource('proprietaires', ProprietaireController::class)->only(['store', 'update', 'destroy']);
            Route::get('rapports/proprietaires', [ProprietaireController::class, 'rapport']);
            // Rapports et exports CSV de la période (?du=&au=, par défaut le mois en cours).
            Route::get('rapports/ventes', [RapportController::class, 'ventes']);
            Route::get('exports/ventes.csv', [RapportController::class, 'exportVentes']);
            Route::get('exports/lignes.csv', [RapportController::class, 'exportLignes']);
            Route::get('exports/mouvements.csv', [RapportController::class, 'exportMouvements']);
            Route::get('exports/stock.csv', [RapportController::class, 'exportStock']);
            Route::get('exports/retours.csv', [RapportController::class, 'exportRetours']);
            Route::get('exports/proprietaires.csv', [RapportController::class, 'exportProprietaires']);
            Route::apiResource('promotions', PromotionController::class)->only(['store', 'update', 'destroy']);
            Route::apiResource('users', UserController::class)->only(['index', 'store', 'update']);
        });
    });
});
