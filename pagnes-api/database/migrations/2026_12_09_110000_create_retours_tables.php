<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retours partiels : le client rapporte une partie des articles d'un ticket.
 * - `retours` : montant rendu (net encaissé des articles), d'abord imputé sur ce qui reste dû de la vente
 *   (`dette_reduite`), le reste remboursé (`montant_rembourse`, au moyen `paiement_mode`) ou crédité en avoir.
 * - `retour_lignes` : quantité rendue par ligne de vente, quantité remise en stock, montant et coût.
 * - `lignes_vente.quantite_retournee` / `stock_retourne`, `ventes.montant_retourne` : cumuls, pour ne jamais
 *   rendre plus que vendu.
 * - Les mouvements de stock gagnent les types `retour` et `reception` (réception d'un bon de commande).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('boutique_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vente_id')->constrained('ventes')->cascadeOnDelete();
            $table->unsignedInteger('montant');
            $table->unsignedInteger('dette_reduite')->default(0);
            $table->unsignedInteger('montant_rembourse')->default(0);
            $table->unsignedInteger('montant_avoir')->default(0);
            $table->string('paiement_mode', 20)->nullable();
            $table->unsignedInteger('cout')->default(0);
            $table->integer('points_retires')->default(0);
            $table->string('motif', 190);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('retour_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retour_id')->constrained('retours')->cascadeOnDelete();
            $table->foreignId('ligne_vente_id')->constrained('lignes_vente')->cascadeOnDelete();
            $table->decimal('quantite', 10, 2);
            $table->decimal('quantite_stock', 10, 2)->default(0);
            $table->unsignedInteger('montant');
            $table->unsignedInteger('cout')->default(0);
            $table->timestamps();
        });
        Schema::table('lignes_vente', function (Blueprint $table) {
            $table->decimal('quantite_retournee', 10, 2)->default(0)->after('manque_stock');
            $table->decimal('stock_retourne', 10, 2)->default(0)->after('quantite_retournee');
        });
        Schema::table('ventes', function (Blueprint $table) {
            $table->unsignedInteger('montant_retourne')->default(0)->after('reste_du');
        });
        Schema::table('operations_compte', function (Blueprint $table) {
            $table->foreignId('retour_id')->nullable()->after('vente_id')->constrained('retours')->nullOnDelete();
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE mouvements MODIFY type ENUM('entree', 'vente', 'annulation', 'ajustement', 'retour', 'reception') NOT NULL");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE mouvements MODIFY type ENUM('entree', 'vente', 'annulation', 'ajustement') NOT NULL");
        }
        Schema::table('operations_compte', function (Blueprint $table) {
            $table->dropConstrainedForeignId('retour_id');
        });
        Schema::table('ventes', fn (Blueprint $t) => $t->dropColumn('montant_retourne'));
        Schema::table('lignes_vente', fn (Blueprint $t) => $t->dropColumn(['quantite_retournee', 'stock_retourne']));
        Schema::dropIfExists('retour_lignes');
        Schema::dropIfExists('retours');
    }
};
