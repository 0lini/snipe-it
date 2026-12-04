<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('oidc_login')->nullable()->default(0);
            $table->string('oidc_issuer', 191)->nullable()->default(null);
            $table->string('oidc_client_id', 191)->nullable()->default(null);
            $table->text('oidc_client_secret')->nullable()->default(null);
            $table->string('oidc_username_claim', 191)->nullable()->default(null);
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn([
                'oidc_login',
                'oidc_issuer',
                'oidc_client_id',
                'oidc_client_secret',
                'oidc_username_claim',
            ]);
        });
    }
};
