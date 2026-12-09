<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compte client : crédit, acomptes, réservations et avoirs.
 *
 * - `clients.solde` : positif = avoir (la boutique doit au client), négatif = dette (le client doit).
 *   `clients.plafond_credit` : dette maximale qu'un vendeur peut accorder (0 = pas de crédit).
 * - Une vente se règle en partie tout de suite (`montant_paye`, au moyen `paiement_mode`), en partie avec
 *   l'avoir du client (`avoir_utilise`), le reste (`credit_accorde`) passe en dette. `reste_du` diminue
 *   à chaque règlement. Une réservation (`reservation`) met les pagnes de côté jusqu'à `retiree_le`.
 * - `operations_compte` : chaque variation du solde, tracée (comme le stock dans mouvements).
 * Les ventes existantes ont été payées en entier : `montant_paye` = total.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->integer('solde')->default(0)->after('points');
            $table->unsignedInteger('plafond_credit')->default(0)->after('solde');
        });

        Schema::table('ventes', function (Blueprint $table) {
            $table->unsignedInteger('montant_paye')->default(0)->after('total');
            $table->unsignedInteger('avoir_utilise')->default(0)->after('montant_paye');
            $table->unsignedInteger('credit_accorde')->default(0)->after('avoir_utilise');
            $table->unsignedInteger('reste_du')->default(0)->after('credit_accorde');
            $table->boolean('reservation')->default(false)->after('reste_du');
            $table->timestamp('retiree_le')->nullable()->after('reservation');
        });
        DB::table('ventes')->update(['montant_paye' => DB::raw('total')]);

        Schema::create('operations_compte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('boutique_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('vente_id')->nullable()->constrained('ventes')->nullOnDelete();
            // credit (dette accordée), avoir_utilise, reglement, avoir_retour, retour_dette, annulation, ajustement
            $table->string('type', 30);
            $table->integer('montant');          // + crédite le client (avoir, dette réduite), − le débite
            $table->integer('solde_apres');
            $table->string('paiement_mode', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('motif', 190)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_compte');
        Schema::table('ventes', function (Blueprint $table) {
            $table->dropColumn(['montant_paye', 'avoir_utilise', 'credit_accorde', 'reste_du', 'reservation', 'retiree_le']);
        });
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['solde', 'plafond_credit']);
        });
    }
};
