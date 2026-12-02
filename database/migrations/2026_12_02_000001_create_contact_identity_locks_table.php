<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contact_identity_locks')) {
            return;
        }

        Schema::create('contact_identity_locks', function (Blueprint $table) {
            $table->integer('business_id')->unsigned();
            $table->char('identity_hash', 64)->charset('ascii')->collation('ascii_bin');
            $table->timestamps();
            $table->unique(['business_id', 'identity_hash'], 'contact_identity_locks_business_identity_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_identity_locks');
    }
};
