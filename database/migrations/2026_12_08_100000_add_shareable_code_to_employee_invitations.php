<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Code d'activation chiffré, gardé uniquement tant qu'il n'a pas été réellement
 * envoyé : le patron peut alors le lire et le donner lui-même à l'employé.
 * Effacé dès l'envoi réussi, la validation, la révocation ou le remplacement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employee_invitations', 'code_ciphertext')) {
            Schema::table('employee_invitations', function (Blueprint $table): void {
                $table->text('code_ciphertext')->nullable()->after('code_hash');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_invitations', 'code_ciphertext')) {
            Schema::table('employee_invitations', function (Blueprint $table): void {
                $table->dropColumn('code_ciphertext');
            });
        }
    }
};
