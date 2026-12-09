<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fournisseurs et bons de commande. Un bon passe de brouillon à envoyé, puis il est réceptionné en
 * une ou plusieurs fois (partiel → reçu) ; chaque réception crée des entrées de stock (mouvements
 * de type `reception`) rattachées au fournisseur et au bon. Annulé tant que rien n'est reçu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fournisseurs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('boutique_id')->nullable()->constrained()->nullOnDelete();
            $table->string('nom', 150);
            $table->string('telephone', 40)->nullable();
            $table->string('adresse', 190)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });
        Schema::create('bons_commande', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('boutique_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('numero');
            $table->foreignId('fournisseur_id')->constrained('fournisseurs')->restrictOnDelete();
            $table->enum('statut', ['brouillon', 'envoye', 'partiel', 'recu', 'annule'])->default('brouillon');
            $table->date('date_prevue')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('envoye_le')->nullable();
            $table->timestamp('recu_le')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'boutique_id', 'numero']);
        });
        Schema::create('bon_commande_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bon_commande_id')->constrained('bons_commande')->cascadeOnDelete();
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();
            $table->enum('unite', ['pagne', 'yard', 'metre']);
            $table->decimal('quantite', 10, 2);
            $table->decimal('quantite_recue', 10, 2)->default(0);
            $table->unsignedInteger('prix_achat_pagne')->nullable();
            $table->timestamps();
        });
        Schema::table('mouvements', function (Blueprint $table) {
            $table->foreignId('fournisseur_id')->nullable()->after('fournisseur')->constrained('fournisseurs')->nullOnDelete();
            $table->foreignId('bon_commande_id')->nullable()->after('fournisseur_id')->constrained('bons_commande')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mouvements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bon_commande_id');
            $table->dropConstrainedForeignId('fournisseur_id');
        });
        Schema::dropIfExists('bon_commande_lignes');
        Schema::dropIfExists('bons_commande');
        Schema::dropIfExists('fournisseurs');
    }
};
